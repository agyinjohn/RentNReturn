<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\Browser;
use Tests\Support\IntegrationTestCase;

/** Every live listing has at least one photo; owners can add photos to existing listings. */
final class ListingPhotosTest extends IntegrationTestCase
{
    private static string $dir;
    private array $created = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir() . '/rnr-photo-fixtures-' . getmypid();
        @mkdir(self::$dir, 0777, true);
        $img = imagecreatetruecolor(640, 480);
        imagefilledrectangle($img, 0, 0, 640, 480, imagecolorallocate($img, 90, 120, 70));
        imagejpeg($img, self::$dir . '/photo.jpg');
        file_put_contents(self::$dir . '/fake.jpg', '<?php echo 1; ?>');
    }

    protected function tearDown(): void
    {
        foreach ($this->db()->query('SELECT file_path FROM listing_images')->fetchAll(\PDO::FETCH_COLUMN) as $path) {
            @unlink(dirname(__DIR__, 2) . '/public/' . $path);
        }
    }

    private function draftListing(int $ownerId): int
    {
        $id = $this->createListing($ownerId);
        $this->db()->exec("UPDATE listings SET published = 0 WHERE id = {$id}");
        return $id;
    }

    private function upload(Browser $b, int $listingId, array $fixtures): void
    {
        $files = [];
        foreach ($fixtures as $i => $f) {
            $files["images[{$i}]"] = new \CURLFile(self::$dir . '/' . $f, 'image/jpeg', $f);
        }
        $this->assertRedirectsTo('/listings/my', $b->post("/listings/{$listingId}/photos", [], true, $files));
    }

    private function message(Browser $b): string
    {
        preg_match('/class="form-(?:error|success)">([^<]+)</', $b->get('/listings/my')->body, $m);
        return html_entity_decode($m[1] ?? '');
    }

    private function published(int $id): bool
    {
        return (bool) $this->db()->query("SELECT published FROM listings WHERE id = {$id}")->fetchColumn();
    }

    public function testListingWithoutAPhotoCannotBePublishedUntilOneIsAdded(): void
    {
        [$owner, $ownerId] = $this->signedInUser('owner');
        $id = $this->draftListing($ownerId);
        $this->assertStringContainsString('0 of 5 photos — add a photo to publish', $owner->get('/listings/my')->body);

        $owner->post("/listings/{$id}/publish");
        $this->assertSame('Add at least one photo before publishing this listing.', $this->message($owner));
        $this->assertFalse($this->published($id));

        $this->upload($owner, $id, ['photo.jpg']);
        $this->assertSame('Photo added.', $this->message($owner));
        $owner->post("/listings/{$id}/publish");
        $this->assertSame('Listing published.', $this->message($owner));
        $this->assertTrue($this->published($id));

        // The photo is shown on the public listing page and the browse cards.
        $path = (string) $this->db()->query("SELECT file_path FROM listing_images WHERE listing_id = {$id}")->fetchColumn();
        $this->assertFileExists(dirname(__DIR__, 2) . '/public/' . $path);
        $slug = (string) $this->db()->query("SELECT slug FROM listings WHERE id = {$id}")->fetchColumn();
        $this->assertStringContainsString('src="/' . $path . '"', $this->browser()->get("/listings/{$slug}")->body);
        $this->assertStringContainsString('src="/' . $path . '"', $this->browser()->get('/listings')->body);
    }

    public function testPhotoChecksAndFivePhotoLimit(): void
    {
        [$owner, $ownerId] = $this->signedInUser('owner');
        $id = $this->draftListing($ownerId);

        $this->upload($owner, $id, ['fake.jpg']);
        $this->assertStringContainsString('Please upload JPEG, PNG or WebP photos', $this->message($owner));
        $this->assertSame(0, (int) $this->db()->query("SELECT COUNT(*) FROM listing_images WHERE listing_id = {$id}")->fetchColumn());

        $this->upload($owner, $id, ['photo.jpg', 'photo.jpg', 'photo.jpg']);
        $this->assertSame('3 photos added.', $this->message($owner));
        $this->upload($owner, $id, ['photo.jpg', 'photo.jpg', 'photo.jpg']);
        $this->assertSame('You can add up to 2 more photos (5 in total).', $this->message($owner));
        $this->upload($owner, $id, ['photo.jpg', 'photo.jpg']);
        $this->assertSame([0, 1, 2, 3, 4], array_map('intval', $this->db()->query("SELECT sort_order FROM listing_images WHERE listing_id = {$id} ORDER BY sort_order")->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertStringNotContainsString('action="/listings/' . $id . '/photos"', $owner->get('/listings/my')->body, 'Upload form hidden at the limit');
    }

    public function testNobodyElseCanAddPhotosOrPublish(): void
    {
        [, $ownerId] = $this->signedInUser('owner');
        $id = $this->draftListing($ownerId);
        $this->db()->exec("INSERT INTO listing_images (listing_id, file_path, sort_order) VALUES ({$id}, 'uploads/listings/x.jpg', 0)");
        [$other] = $this->signedInUser('other');
        $other->post("/listings/{$id}/photos", [], true, ['images[0]' => new \CURLFile(self::$dir . '/photo.jpg', 'image/jpeg')]);
        $other->post("/listings/{$id}/publish");
        $this->assertSame(1, (int) $this->db()->query("SELECT COUNT(*) FROM listing_images WHERE listing_id = {$id}")->fetchColumn());
        $this->assertFalse($this->published($id));
    }
}
