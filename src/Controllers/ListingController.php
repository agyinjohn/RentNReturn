<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Booking\Money;
use App\Booking\RentalPeriod;
use App\Controller;
use App\Database;
use App\Logger;
use App\Security;
use App\Verification\TrustBadge;
use App\Services\AiImageDescriptionServiceInterface;
use App\Services\AiImageDescriptionServiceFactory;

class ListingController extends Controller
{
    public function index(array $params = []): void
    {
        $user = Auth::user($this->config);
        $pdo = Database::get($this->config);
        $keyword = trim((string) ($_GET['q'] ?? ''));
        $category = trim((string) ($_GET['category'] ?? ''));
        $sql = '
            SELECT l.id, l.slug, l.title, l.category, l.item_condition, l.price_daily_pence, l.available_now, l.final_description,
                   ' . TrustBadge::publicNameSql('u') . ' AS owner_name, ' . TrustBadge::sql('u') . ' AS owner_verified,
                   (SELECT file_path FROM listing_images WHERE listing_id = l.id ORDER BY sort_order LIMIT 1) AS cover_image
            FROM listings l
            JOIN users u ON u.id = l.user_id
            WHERE l.published = 1
        ';
        $args = [];
        if ($keyword !== '') {
            $sql .= ' AND (l.title LIKE ? OR l.final_description LIKE ?)';
            $arg = '%' . $keyword . '%';
            $args[] = $arg;
            $args[] = $arg;
        }
        if ($category !== '' && isset($this->config['categories']) && in_array($category, array_values($this->config['categories']), true)) {
            $sql .= ' AND l.category = ?';
            $args[] = $category;
        }
        $sql .= ' ORDER BY l.updated_at DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        $listings = $stmt->fetchAll();
        $categories = $this->config['categories'];
        include $this->config['base_path'] . '/templates/listings/index.php';
    }

    public function createForm(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $error = $_SESSION['listing_error'] ?? null;
        unset($_SESSION['listing_error']);
        $aiAvailable = AiImageDescriptionServiceFactory::isConfigured($this->config['ai']);
        include $this->config['base_path'] . '/templates/listings/create.php';
    }

    /**
     * Step 1: upload one photo → AI suggests title/description → review step.
     * If AI is not configured, fails, or the user hit their AI limit, the photo is kept and the
     * review step asks the owner to write the title and description themselves.
     */
    public function describeImage(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $uploadConfig = $this->config['upload'];
        // Drafts are stored outside public/ and served only to their owner (see draftImage()).
        $uploadDir = $uploadConfig['draft_images_path'];
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0750, true);
        }
        $allowedTypes = $uploadConfig['allowed_types'];
        $maxSize = $uploadConfig['max_size_mb'] * 1024 * 1024;

        $errors = [];
        $uploadError = $_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            // Rejected by PHP's own upload_max_filesize/post_max_size before the app sees it.
            $errors[] = 'Please upload a JPEG, PNG or WebP photo under ' . $uploadConfig['max_size_mb'] . ' MB.';
        } elseif ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['image']['tmp_name'])) {
            $errors[] = 'Please upload one photo.';
        } else {
            $tmp = $_FILES['image']['tmp_name'];
            $size = $_FILES['image']['size'];
            $type = Security::detectImageType($tmp, $uploadConfig);
            if ($size > $maxSize || $type === null || !in_array($type, $allowedTypes, true)) {
                $errors[] = 'Please upload a JPEG, PNG or WebP photo under ' . $uploadConfig['max_size_mb'] . ' MB.';
            } else {
                $ext = Security::imageExtension($type);
                if ($ext === null) {
                    $errors[] = 'Invalid image type.';
                } else {
                    $this->discardDraftImage();
                    $basename = 'draft_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $path = $uploadDir . DIRECTORY_SEPARATOR . $basename;
                    if (!move_uploaded_file($tmp, $path)) {
                        $errors[] = 'Could not save image.';
                    } elseif (!AiImageDescriptionServiceFactory::isConfigured($this->config['ai'])) {
                        $this->startDraft($path);
                    } elseif (!$this->allowAiRequest((int) $user['id'])) {
                        $this->startDraft($path, null, 'You have used your automatic descriptions for now, so please write the title and description yourself.');
                    } else {
                        try {
                            $result = $this->getAiService()->describeImages([$path]);
                        } catch (\Throwable $e) {
                            Logger::warning('AI description failed', ['error' => $e->getMessage()]);
                            $result = null;
                        }
                        $this->startDraft($path, $result, $result === null
                            ? 'We could not generate a description automatically this time, so please write the title and description yourself.'
                            : null);
                    }
                }
            }
        }
        if ($errors !== []) {
            $_SESSION['listing_error'] = implode(' ', $errors);
        }
        $this->redirect('/listings/create');
    }

    /** Save the uploaded photo as the session's listing draft (with AI suggestions if any) and go to review. */
    private function startDraft(string $imagePath, ?array $aiResult = null, ?string $notice = null): void
    {
        $_SESSION['listing_draft'] = [
            'image_path' => $imagePath,
            'suggested_title' => (string) ($aiResult['title'] ?? ''),
            'suggested_description' => (string) ($aiResult['description'] ?? ''),
            'attributes' => $aiResult['attributes'] ?? [],
            'ai_notice' => $notice,
        ];
        $this->redirect('/listings/create/review');
    }

    public function create(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $draft = $_SESSION['listing_draft'] ?? null;
        if (!$draft || empty($draft['title']) || empty($draft['final_description'])) {
            $_SESSION['listing_error'] = 'Please start by uploading a photo and approving the description.';
            $this->redirect('/listings/create');
            return;
        }

        $uploadConfig = $this->config['upload'];
        $uploadDir = $uploadConfig['listing_images_path'];
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $title = trim((string) $draft['title']);
        $finalDescription = trim((string) $draft['final_description']);
        $category = (string) ($_POST['category'] ?? '');
        $condition = (string) ($_POST['condition'] ?? '');
        // Parsed straight into integer pence — no floating-point money.
        $pricePence = Money::parsePounds((string) ($_POST['price_daily'] ?? ''));
        $availableNow = isset($_POST['available_now']) && $_POST['available_now'] === '1';
        $availableFrom = !empty($_POST['available_from']) ? (string) $_POST['available_from'] : null;
        $availableUntil = !empty($_POST['available_until']) ? (string) $_POST['available_until'] : null;
        $allowedTypes = $uploadConfig['allowed_types'];
        $maxSize = $uploadConfig['max_size_mb'] * 1024 * 1024;
        $maxFiles = $uploadConfig['max_files'];

        $errors = [];
        if (!in_array($category, array_values($this->config['categories']), true)) {
            $errors[] = 'Please select a valid category.';
        }
        if (!in_array($condition, array_values($this->config['conditions']), true)) {
            $errors[] = 'Please select a valid condition.';
        }
        $maxPrice = $this->config['bookings']['max_price_pence'];
        if ($pricePence === null || $pricePence < 1 || $pricePence > $maxPrice) {
            $errors[] = 'Please enter a daily price between £0.01 and ' . Money::format($maxPrice) . ', for example 12.50.';
        }
        if ($availableFrom && !\DateTimeImmutable::createFromFormat('!Y-m-d', $availableFrom)) {
            $errors[] = 'Available-from date is invalid.';
        }
        if ($availableUntil && !\DateTimeImmutable::createFromFormat('!Y-m-d', $availableUntil)) {
            $errors[] = 'Available-until date is invalid.';
        }
        if ($availableFrom && $availableUntil && $availableFrom > $availableUntil) {
            $errors[] = 'Available-until date must be on or after available-from date.';
        }
        $extraFiles = [];
        if (!empty($_FILES['images']['name'][0])) {
            $count = count($_FILES['images']['name']);
            if ($count > $maxFiles - 1) {
                $errors[] = 'You can add at most ' . ($maxFiles - 1) . ' more photos (5 total).';
            } else {
                for ($i = 0; $i < $count; $i++) {
                    $tmp = $_FILES['images']['tmp_name'][$i];
                    $size = $_FILES['images']['size'][$i];
                    $type = Security::detectImageType($tmp, $uploadConfig);
                    if (!is_uploaded_file($tmp) || $size > $maxSize || $type === null || !in_array($type, $allowedTypes, true)) {
                        $errors[] = 'Please upload JPEG, PNG or WebP photos under ' . $uploadConfig['max_size_mb'] . ' MB each.';
                        break;
                    }
                    $ext = Security::imageExtension($type);
                    if ($ext === null) {
                        $errors[] = 'Invalid image type.';
                        break;
                    }
                    $extraFiles[] = ['tmp' => $tmp, 'ext' => $ext];
                }
            }
        }
        if ($errors !== []) {
            $_SESSION['listing_error'] = implode(' ', $errors);
            $this->redirect('/listings/create/details');
            return;
        }

        $slug = $this->uniqueSlug($title);
        $pdo = Database::get($this->config);
        $pdo->prepare('
            INSERT INTO listings (user_id, title, slug, category, item_condition, price_daily_pence, final_description, ai_suggested_description, available_now, available_from, available_until, published)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
        ')->execute([
            $user['id'],
            $title,
            $slug,
            $category,
            $condition,
            $pricePence,
            $finalDescription,
            ($draft['suggested_description'] ?? '') !== '' ? $draft['suggested_description'] : null,
            $availableNow ? 1 : 0,
            $availableFrom ?: null,
            $availableUntil ?: null,
        ]);
        $listingId = (int) $pdo->lastInsertId();

        $draftPath = $this->draftImagePath();
        if ($draftPath !== null) {
            $basename = $listingId . '_0_' . bin2hex(random_bytes(4)) . '.' . pathinfo($draftPath, PATHINFO_EXTENSION);
            $newPath = $uploadDir . DIRECTORY_SEPARATOR . $basename;
            if (!@rename($draftPath, $newPath)) {
                // rename() can fail across filesystems; fall back to copy + delete.
                copy($draftPath, $newPath);
                @unlink($draftPath);
            }
            $pdo->prepare('INSERT INTO listing_images (listing_id, file_path, sort_order) VALUES (?, ?, ?)')->execute([$listingId, 'uploads/listings/' . $basename, 0]);
        }
        foreach ($extraFiles as $idx => $file) {
            $basename = $listingId . '_' . ($idx + 1) . '_' . bin2hex(random_bytes(4)) . '.' . $file['ext'];
            $path = $uploadDir . DIRECTORY_SEPARATOR . $basename;
            move_uploaded_file($file['tmp'], $path);
            $pdo->prepare('INSERT INTO listing_images (listing_id, file_path, sort_order) VALUES (?, ?, ?)')->execute([$listingId, 'uploads/listings/' . $basename, $idx + 1]);
        }

        unset($_SESSION['listing_draft']);
        $_SESSION['listing_success'] = 'Listing saved. You can publish it from My Listings.';
        $this->redirect('/listings/my');
    }

    public function reviewForm(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $listingId = (int) ($_GET['listing_id'] ?? 0);
        $draft = $_SESSION['listing_draft'] ?? null;

        if ($listingId > 0) {
            $pdo = Database::get($this->config);
            $stmt = $pdo->prepare('SELECT * FROM listings WHERE id = ? AND user_id = ?');
            $stmt->execute([$listingId, $user['id']]);
            $listing = $stmt->fetch();
            if (!$listing) {
                $this->redirect('/listings/my');
                return;
            }
            $attrs = $listing['ai_detected_attributes'] ? json_decode($listing['ai_detected_attributes'], true) : [];
            $suggestedTitle = $attrs['suggested_title'] ?? $listing['title'];
            unset($attrs['suggested_title']);
            $listing['ai_suggested_description'] = $listing['ai_suggested_description'] ?? '';
            $fromDraft = false;
        } elseif ($draft) {
            $listing = [
                'id' => null,
                'title' => $draft['suggested_title'] ?? '',
                'ai_suggested_description' => $draft['suggested_description'] ?? '',
            ];
            $suggestedTitle = $draft['suggested_title'] ?? '';
            $attrs = $draft['attributes'] ?? [];
            $fromDraft = true;
            $manual = ($draft['suggested_description'] ?? '') === '';
            $aiNotice = $draft['ai_notice'] ?? null;
            $draftImageUrl = $this->draftImagePath() !== null ? '/listings/create/draft-image' : null;
        } else {
            $this->redirect('/listings/create');
            return;
        }
        $conditions = $this->config['conditions'];
        $categories = $this->config['categories'];
        include $this->config['base_path'] . '/templates/listings/review.php';
    }

    public function saveFromReview(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $listingId = (int) ($_POST['listing_id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? ''));
        $finalDescription = trim((string) ($_POST['final_description'] ?? ''));
        if ($title === '' || $finalDescription === '') {
            if ($listingId > 0) {
                $this->redirect('/listings/create/review?listing_id=' . $listingId);
            } else {
                $this->redirect('/listings/create/review');
            }
            return;
        }
        if ($listingId > 0) {
            $pdo = Database::get($this->config);
            $stmt = $pdo->prepare('SELECT id, slug FROM listings WHERE id = ? AND user_id = ?');
            $stmt->execute([$listingId, $user['id']]);
            $listing = $stmt->fetch();
            if (!$listing) {
                $this->redirect('/listings/my');
                return;
            }
            $newSlug = $this->uniqueSlug($title, $listingId);
            $pdo->prepare('UPDATE listings SET title = ?, slug = ?, final_description = ? WHERE id = ?')->execute([$title, $newSlug, $finalDescription, $listingId]);
            $_SESSION['listing_success'] = 'Listing saved. You can publish it from My Listings.';
            $this->redirect('/listings/my');
            return;
        }
        $draft = $_SESSION['listing_draft'] ?? null;
        if ($draft) {
            $draft['title'] = $title;
            $draft['final_description'] = $finalDescription;
            $_SESSION['listing_draft'] = $draft;
        }
        $this->redirect('/listings/create/details');
    }

    public function detailsForm(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $draft = $_SESSION['listing_draft'] ?? null;
        if (!$draft || empty($draft['title']) || empty($draft['final_description'])) {
            $_SESSION['listing_error'] = 'Please start by uploading a photo and approving the description.';
            $this->redirect('/listings/create');
            return;
        }
        $error = $_SESSION['listing_error'] ?? null;
        unset($_SESSION['listing_error']);
        $categories = $this->config['categories'];
        $conditions = $this->config['conditions'];
        $draftImageUrl = $this->draftImagePath() !== null ? '/listings/create/draft-image' : null;
        include $this->config['base_path'] . '/templates/listings/details.php';
    }

    public function myListings(array $params = []): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('
            SELECT l.*, (SELECT file_path FROM listing_images WHERE listing_id = l.id ORDER BY sort_order LIMIT 1) AS cover_image,
                   (SELECT COUNT(*) FROM listing_images WHERE listing_id = l.id) AS photo_count
            FROM listings l WHERE l.user_id = ?
            ORDER BY l.updated_at DESC
        ');
        $stmt->execute([$user['id']]);
        $listings = $stmt->fetchAll();
        $success = $_SESSION['listing_success'] ?? null;
        $error = $_SESSION['listing_error'] ?? null;
        unset($_SESSION['listing_success'], $_SESSION['listing_error']);
        $maxPhotos = $this->config['upload']['max_files'];
        $conditions = $this->config['conditions'];
        $categories = $this->config['categories'];
        include $this->config['base_path'] . '/templates/listings/my.php';
    }

    public function show(array $params): void
    {
        $slug = $params['slug'] ?? '';
        if ($slug === '') {
            $this->redirect('/listings');
            return;
        }
        $user = Auth::user($this->config);
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('
            SELECT l.*, ' . TrustBadge::publicNameSql('u') . ' AS owner_name, ' . TrustBadge::sql('u') . ' AS owner_verified
            FROM listings l
            JOIN users u ON u.id = l.user_id
            WHERE l.slug = ? AND l.published = 1
        ');
        $stmt->execute([$slug]);
        $listing = $stmt->fetch();
        if (!$listing) {
            http_response_code(404);
            include $this->config['base_path'] . '/templates/404.php';
            return;
        }
        $stmt = $pdo->prepare('SELECT file_path, sort_order FROM listing_images WHERE listing_id = ? ORDER BY sort_order');
        $stmt->execute([$listing['id']]);
        $listing['images'] = $stmt->fetchAll();
        $conditions = $this->config['conditions'];
        $categories = $this->config['categories'];
        $today = RentalPeriod::today()->format('Y-m-d');
        $rules = $this->config['bookings'];
        include $this->config['base_path'] . '/templates/listings/show.php';
    }

    public function publish(array $params): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $id = (int) ($params['id'] ?? 0);
        $pdo = Database::get($this->config);
        // Every live listing must show at least one photo.
        $stmt = $pdo->prepare('UPDATE listings l SET l.published = 1 WHERE l.id = ? AND l.user_id = ? AND EXISTS (SELECT 1 FROM listing_images i WHERE i.listing_id = l.id)');
        $stmt->execute([$id, $user['id']]);
        if ($stmt->rowCount() === 1 || $this->listingIsPublished($id, (int) $user['id'])) {
            $_SESSION['listing_success'] = 'Listing published.';
        } else {
            $_SESSION['listing_error'] = 'Add at least one photo before publishing this listing.';
        }
        $this->redirect('/listings/my');
    }

    /** Owner adds photos to an existing listing (up to the 5-photo limit), with the same checks as listing creation. */
    public function addPhotos(array $params): void
    {
        $user = Auth::user($this->config);
        $id = (int) ($params['id'] ?? 0);
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('SELECT COUNT(i.id) AS photos, COALESCE(MAX(i.sort_order), -1) AS last_sort FROM listings l LEFT JOIN listing_images i ON i.listing_id = l.id WHERE l.id = ? AND l.user_id = ? GROUP BY l.id');
        $stmt->execute([$id, $user['id']]);
        $listing = $stmt->fetch();
        if (!$listing) {
            $this->redirect('/listings/my');
            return;
        }
        $uploadConfig = $this->config['upload'];
        $room = $uploadConfig['max_files'] - (int) $listing['photos'];
        $names = array_values(array_filter((array) ($_FILES['images']['name'] ?? []), static fn ($n) => $n !== ''));
        $error = null;
        $files = [];
        if ($names === []) {
            $error = 'Please choose at least one photo.';
        } elseif (count($names) > $room) {
            $error = $room > 0 ? "You can add up to {$room} more photo" . ($room === 1 ? '' : 's') . " (5 in total)." : 'This listing already has the maximum of 5 photos.';
        } else {
            $maxSize = $uploadConfig['max_size_mb'] * 1024 * 1024;
            foreach (array_keys($names) as $i) {
                $tmp = $_FILES['images']['tmp_name'][$i] ?? '';
                $type = $tmp !== '' ? Security::detectImageType($tmp, $uploadConfig) : null;
                if (($_FILES['images']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)
                    || $_FILES['images']['size'][$i] > $maxSize || $type === null || !in_array($type, $uploadConfig['allowed_types'], true)) {
                    $error = 'Please upload JPEG, PNG or WebP photos under ' . $uploadConfig['max_size_mb'] . ' MB each.';
                    break;
                }
                $files[] = ['tmp' => $tmp, 'ext' => Security::imageExtension($type)];
            }
        }
        if ($error !== null) {
            unset($_SESSION['listing_success']);
            $_SESSION['listing_error'] = $error;
            $this->redirect('/listings/my');
            return;
        }
        $uploadDir = $uploadConfig['listing_images_path'];
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $sort = (int) $listing['last_sort'];
        foreach ($files as $file) {
            $sort++;
            $basename = $id . '_' . $sort . '_' . bin2hex(random_bytes(4)) . '.' . $file['ext'];
            if (move_uploaded_file($file['tmp'], $uploadDir . DIRECTORY_SEPARATOR . $basename)) {
                $pdo->prepare('INSERT INTO listing_images (listing_id, file_path, sort_order) VALUES (?, ?, ?)')->execute([$id, 'uploads/listings/' . $basename, $sort]);
            }
        }
        unset($_SESSION['listing_error']);
        $_SESSION['listing_success'] = count($files) === 1 ? 'Photo added.' : count($files) . ' photos added.';
        $this->redirect('/listings/my');
    }

    private function listingIsPublished(int $id, int $ownerId): bool
    {
        $stmt = Database::get($this->config)->prepare('SELECT published FROM listings WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $ownerId]);
        return (bool) $stmt->fetchColumn();
    }

    public function unpublish(array $params): void
    {
        $user = Auth::user($this->config);
        if (!$user) {
            $this->redirect('/login');
            return;
        }
        $id = (int) ($params['id'] ?? 0);
        $pdo = Database::get($this->config);
        $stmt = $pdo->prepare('UPDATE listings SET published = 0 WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user['id']]);
        $_SESSION['listing_success'] = 'Listing unpublished.';
        $this->redirect('/listings/my');
    }

    /** Stream the signed-in user's own draft photo (drafts are not publicly addressable). */
    public function draftImage(array $params = []): void
    {
        $path = $this->draftImagePath();
        $type = $path !== null ? Security::detectImageType($path, $this->config['upload']) : null;
        if ($type === null) {
            http_response_code(404);
            return;
        }
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        readfile($path);
    }

    /** Path of the current session's draft image, only if it really is inside the drafts directory. */
    private function draftImagePath(): ?string
    {
        $path = $_SESSION['listing_draft']['image_path'] ?? null;
        $dir = realpath($this->config['upload']['draft_images_path']);
        $real = is_string($path) ? realpath($path) : false;
        if ($dir === false || $real === false || !str_starts_with($real, $dir . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }
        return $real;
    }

    /** Delete an abandoned draft image when the user starts a new listing draft. */
    private function discardDraftImage(): void
    {
        $path = $this->draftImagePath();
        if ($path !== null) {
            @unlink($path);
        }
        unset($_SESSION['listing_draft']);
    }

    private function uniqueSlug(string $title, int $excludeId = 0): string
    {
        $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
        if ($slug === '') {
            $slug = 'listing';
        }
        $pdo = Database::get($this->config);
        $base = $slug;
        $n = 0;
        do {
            $candidate = $n === 0 ? $base : $base . '-' . $n;
            $stmt = $pdo->prepare('SELECT id FROM listings WHERE slug = ? AND id != ?');
            $stmt->execute([$candidate, $excludeId]);
            if (!$stmt->fetch()) {
                return $candidate;
            }
            $n++;
        } while (true);
    }

    private function getAiService(): AiImageDescriptionServiceInterface
    {
        return AiImageDescriptionServiceFactory::create($this->config['ai']);
    }
}
