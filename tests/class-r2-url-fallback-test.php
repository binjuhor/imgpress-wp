#!/usr/bin/env php
<?php

/** Standalone checks that media URLs only point at R2 when that exact file is there. */

define('ABSPATH', __DIR__ . '/../');

$base = sys_get_temp_dir() . '/imgpress-r2-fallback-' . getmypid();
mkdir($base . '/2026/01', 0777, true);
register_shutdown_function(function () use ($base) {
    array_map('unlink', glob($base . '/2026/01/*'));
    rmdir($base . '/2026/01');
    rmdir($base . '/2026');
    rmdir($base);
});

$attached = [
    1 => '2026/01/up.jpg',          // uploaded, "medium" size never reached R2
    2 => '2026/01/local.jpg',       // never uploaded
    3 => '2026/01/failed.jpg',      // failed re-upload, local copy present
    4 => '2026/01/gone.jpg',        // failed re-upload, local copy gone
    5 => '2026/01/big-scaled.jpg',  // WordPress scaled original
];
$r2 = [
    1 => ['status' => 'uploaded', 'key' => $attached[1], 'sizes' => ['thumbnail' => '2026/01/up-150x150.jpg']],
    3 => ['status' => 'failed', 'key' => $attached[3], 'sizes' => []],
    4 => ['status' => 'failed', 'key' => $attached[4], 'sizes' => []],
    5 => ['status' => 'uploaded', 'key' => $attached[5], 'sizes' => ['thumbnail' => '2026/01/big-150x150.jpg']],
];
foreach (['up', 'up-300x300', 'local', 'failed', 'big'] as $name) {
    touch("{$base}/2026/01/{$name}.jpg");
}

function wp_upload_dir() { return ['baseurl' => 'https://site.test/uploads', 'basedir' => $GLOBALS['base']]; }
function add_filter(...$args) {}
function get_post_meta($id, $key, $single = false) { return $GLOBALS['r2'][$id] ?? ''; }
function get_attached_file($id) { return $GLOBALS['base'] . '/' . $GLOBALS['attached'][$id]; }

$wpdb = new class {
    public string $postmeta = 'wp_postmeta';
    private array $names = [];
    public function prepare($sql, $names) { $this->names = $names; return $sql; }
    public function get_results($sql) {
        $rows = [];
        foreach ($GLOBALS['attached'] as $id => $file) {
            if (in_array($file, $this->names, true)) {
                $rows[] = (object) ['post_id' => $id, 'meta_value' => $file];
            }
        }
        return $rows;
    }
};

require_once __DIR__ . '/../includes/class-config.php';
require_once __DIR__ . '/../includes/class-settings.php';
require_once __DIR__ . '/../includes/class-r2-url-rewriter.php';

function rewriter(bool $rewriteContent): ImgPress\R2_URL_Rewriter
{
    $class = new ReflectionClass(ImgPress\Settings::class);
    $settings = $class->newInstanceWithoutConstructor();
    $options = $class->getProperty('options');
    $options->setAccessible(true);
    $options->setValue($settings, [
        'r2_enabled' => true,
        'r2_custom_domain' => 'cdn.test',
        'r2_rewrite_content' => $rewriteContent,
    ]);
    return new ImgPress\R2_URL_Rewriter($settings);
}

$failures = 0;
function check(string $name, $actual, $expected): void
{
    $ok = $actual === $expected;
    $GLOBALS['failures'] += $ok ? 0 : 1;
    echo ($ok ? '[✓] ' : '[✗] ') . $name . ($ok ? '' : ' got ' . var_export($actual, true)) . "\n";
}

const LOCAL = 'https://site.test/uploads/2026/01/';
const CDN = 'https://cdn.test/2026/01/';
$rw = rewriter(true);

check('uploaded attachment uses R2', $rw->filterAttachmentUrl(LOCAL . 'up.jpg', 1), CDN . 'up.jpg');
check('not uploaded stays local', $rw->filterAttachmentUrl(LOCAL . 'local.jpg', 2), LOCAL . 'local.jpg');
check('failed with local copy stays local', $rw->filterAttachmentUrl(LOCAL . 'failed.jpg', 3), LOCAL . 'failed.jpg');
check('failed without local copy uses R2', $rw->filterAttachmentUrl(LOCAL . 'gone.jpg', 4), CDN . 'gone.jpg');

check('recorded size uses R2', $rw->filterImageSrc([CDN . 'up-150x150.jpg', 1, 1], 1)[0], CDN . 'up-150x150.jpg');
check('unrecorded size returns to local', $rw->filterImageSrc([CDN . 'up-300x300.jpg', 1, 1], 1)[0], LOCAL . 'up-300x300.jpg');
check('size missing everywhere uses full image', $rw->filterImageSrc([CDN . 'up-9x9.jpg', 1, 1], 1)[0], CDN . 'up.jpg');

$srcset = $rw->filterImageSrcset([
    150 => ['url' => LOCAL . 'up-150x150.jpg'],
    300 => ['url' => 'http://site.test/uploads/2026/01/up-300x300.jpg'],
    999 => ['url' => LOCAL . 'up-9x9.jpg'],
], [], '', [], 1);
check('srcset is resolved per size', array_map(fn($s) => $s['url'], $srcset), [
    150 => CDN . 'up-150x150.jpg',
    300 => LOCAL . 'up-300x300.jpg',
]);

$cases = [
    'uploaded file' => [LOCAL . 'up.jpg', CDN . 'up.jpg'],
    'uploaded size' => [LOCAL . 'up-150x150.jpg', CDN . 'up-150x150.jpg'],
    'size not uploaded' => [LOCAL . 'up-300x300.jpg', LOCAL . 'up-300x300.jpg'],
    'file not uploaded' => [LOCAL . 'local.jpg', LOCAL . 'local.jpg'],
    'size of scaled original' => [LOCAL . 'big-150x150.jpg', CDN . 'big-150x150.jpg'],
    'unscaled original' => [LOCAL . 'big.jpg', LOCAL . 'big.jpg'],
    'hardcoded R2 URL without R2 copy' => [CDN . 'local.jpg', LOCAL . 'local.jpg'],
    'unrelated URL' => ['https://other.test/a.jpg', 'https://other.test/a.jpg'],
];
foreach ($cases as $name => [$in, $out]) {
    check("content: {$name}", $rw->filterTheContent("<img src=\"{$in}\">"), "<img src=\"{$out}\">");
}
check('content: srcset list and query string',
    $rw->filterTheContent('<img srcset="' . LOCAL . 'up.jpg 1x, ' . LOCAL . 'local.jpg?v=1 2x">'),
    '<img srcset="' . CDN . 'up.jpg 1x, ' . LOCAL . 'local.jpg?v=1 2x">');

$off = rewriter(false);
check('rewriting off: local URL untouched', $off->filterTheContent(LOCAL . 'up.jpg'), LOCAL . 'up.jpg');
check('rewriting off: broken R2 URL still rescued', $off->filterTheContent(CDN . 'local.jpg'), LOCAL . 'local.jpg');

echo $failures ? "{$failures} failed\n" : "All tests passed!\n";
exit($failures ? 1 : 0);
