<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}

[, $directory, $archive] = $argv;
$prefix = 'cloudprint-woocommerce/';
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Cannot create archive');
}

$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $path = substr($file->getPathname(), strlen($directory) + 1);
    if ($file->isLink()) {
        throw new RuntimeException("Unexpected symlink: $path");
    }
    if (preg_match('~(^|/)(\.|tests?/|examples?/|docs?/|dist/|other/|tmp/|AGENTS\.md|psalm-autoload\.php)~i', $path)
        || preg_match('~\.(sh|neon|xml|ya?ml|phar|pem)$~i', $path)
        || in_array($path, ['composer.json', 'composer.lock'], true)) {
        continue;
    }
    $files[$path] = $file->getPathname();
}
ksort($files);
foreach ($files as $path => $file) {
    if (!$zip->addFile($file, $prefix . $path) || !$zip->setMtimeName($prefix . $path, 946684800)) {
        throw new RuntimeException("Cannot archive $path");
    }
}
if (!$zip->close() || $zip->open($archive, ZipArchive::RDONLY) !== true) {
    throw new RuntimeException('Cannot read completed archive');
}

$required = [
    'LICENSE', 'THIRD_PARTY_NOTICES.txt', 'readme.txt', 'assets/Onest-OFL.txt', 'assets/Unbounded-OFL.txt',
    'cloudprint-woocommerce.php', 'languages/language-preference.php',
    'assets/admin.css', 'assets/language.js', 'assets/slip-editor.js',
    'assets/logo.svg', 'assets/connection-printer.svg', 'assets/store.svg',
    'vendor/autoload.php', 'vendor/mpdf/mpdf/src/Mpdf.php', 'vendor/setasign/fpdi/src/PdfReader/PdfReader.php',
    'vendor/mpdf/mpdf/ttfonts/DejaVuSans.ttf', 'vendor/mpdf/mpdf/LICENSE.txt',
];
require $directory . '/languages/language-preference.php';
foreach (array_keys(\CPConnector\UI\LANGUAGES) as $language) {
    $required[] = 'languages/' . $language . '.json';
}
foreach ($required as $path) {
    if ($zip->locateName($prefix . $path) === false) {
        throw new RuntimeException("Missing package file: $path");
    }
}
for ($index = 0; $index < $zip->numFiles; $index++) {
    $path = $zip->getNameIndex($index);
    $file = substr($path, strlen($prefix));
    $allowed = in_array($file, ['LICENSE', 'THIRD_PARTY_NOTICES.txt', 'readme.txt'], true)
        || preg_match('~^[a-z-]+\.php$~D', $file)
        || preg_match('~^assets/[A-Za-z0-9.-]+\.(?:css|js|svg|txt|woff2)$~D', $file)
        || (str_starts_with($file, 'languages/') && in_array($file, $required, true))
        || str_starts_with($file, 'vendor/');
    if (!str_starts_with($path, $prefix) || !$allowed
        || preg_match('~(^|/)(\.|connector/|dev/|tests?/)|\.(key|sqlite|pem|phar|sh|lock)$~i', $path)) {
        throw new RuntimeException("Unexpected package entry: $path");
    }
}
printf("Verified %d archive entries.\n", $zip->numFiles);
$zip->close();
