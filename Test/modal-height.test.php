<?php
declare(strict_types=1);

// Magento's PHP compiler can evaluate mixed units before the browser sees calc().
require dirname(__DIR__, 5) . '/vendor/autoload.php';
$parser = new Less_Parser(['relativeUrls' => false, 'compress' => true]);
$parser->parse('@page-header-action__height: 40px;');
$parser->parseFile(__DIR__ . '/../view/adminhtml/web/css/source/_module.less', '');
$css = $parser->getCss();
foreach (['js-launcher-dialog' => 90, 'js-launcher-home' => 170] as $class => $offset) {
    if (!preg_match_all('/\.' . $class . '\s*\{[^}]*?max-height:\s*([^;}]+)/', $css, $matches)) {
        throw new RuntimeException("Missing height limit for $class");
    }
    foreach ($matches[1] as $height) {
        if ($height !== "calc(75vh - {$offset}px)") {
            throw new RuntimeException("Unexpected height limit for $class: $height");
        }
    }
}
echo "PASS: Magento preserves launcher height calculations\n";
