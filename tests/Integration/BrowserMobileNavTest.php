<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/** Header menu in a real browser: hamburger on phones, full menu on desktop, still works without JavaScript. */
final class BrowserMobileNavTest extends IntegrationTestCase
{
    public function testCompactMenuOnPhonesAndFullMenuOnDesktop(): void
    {
        $root = trim((string) @shell_exec('npm root -g 2>/dev/null'));
        if ($root === '' || !is_dir($root . '/playwright')) {
            $this->markTestSkipped('Playwright is not installed.');
        }
        $email = $this->uniqueEmail('navadmin');
        $id = $this->createUser($email);
        $this->db()->exec("UPDATE users SET role = 'admin' WHERE id = {$id}");
        $output = (string) shell_exec('node ' . escapeshellarg(dirname(__DIR__) . '/browser/mobile_nav.js') . ' ' . escapeshellarg(static::$url) . ' ' . escapeshellarg($email) . ' correct-horse 2>&1');
        $r = json_decode(trim((string) strrchr("\n" . trim($output), "\n")), true);
        $this->assertIsArray($r, "Browser script failed:\n" . $output);

        $this->assertTrue($r['phone']['toggleVisible'], 'Menu button shown on phones');
        $this->assertFalse($r['phone']['menuVisibleBefore'], 'Links hidden until the button is pressed');
        $this->assertSame('true', $r['phone']['expanded']);
        $this->assertTrue($r['phone']['menuVisibleAfter'], 'Links shown after pressing the button');
        $this->assertLessThan(70, $r['phone']['headerHeight'], 'Compact header on phones');
        $this->assertTrue($r['phone']['closedByEscape'], 'Escape closes the menu');
        $this->assertFalse($r['desktop']['toggleVisible'], 'No menu button on desktop');
        $this->assertTrue($r['desktop']['menuVisible'], 'Full menu on desktop');
        $this->assertTrue($r['noJs']['menuVisible'], 'Without JavaScript the menu stays visible');
        foreach ($r['admin'] as $width => $a) {
            $this->assertLessThan(90, $a['headerHeight'], "Admin menu fits on one row at {$width}px (no wrapped second line)");
            $this->assertSame($width <= 1100, $a['toggleVisible'], "Hamburger only at {$width}px and below 1100px");
            $this->assertSame($width > 1100, $a['adminLinkVisible'], "Admin link in the bar at {$width}px");
        }
    }
}
