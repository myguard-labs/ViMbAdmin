<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$config = file_get_contents($root . '/contrib/angie/vimbadmin.conf');
if ($config === false || preg_match('/^map \$args \$vimb_bad_args \{\n(.*?)^\}/ms', $config, $map) !== 1
    || preg_match('/^\s+"~\*(\^.*\$)" 0;$/m', $map[1], $regex) !== 1) {
    throw new RuntimeException('Could not find the Angie argument allowlist');
}
$allowedArgs = '~' . $regex[1] . '~iD';

$header = file_get_contents($root . '/application/views/header-css.phtml');
if ($header === false
    || preg_match('~href="\{genUrl\}/css/(min\.bundle-v\d+\.css)\?([^"]+)"~', $header, $bundle) !== 1
    || preg_match('~href="\{genUrl\}/css/(815-bootstrap-icons[\w.-]*\.css)"~', $header, $source) !== 1) {
    throw new RuntimeException('Expected a cache-busted bundle and a standalone Bootstrap Icons stylesheet');
}

$bundlePath = $root . '/public/css/' . $bundle[1];
if (!is_file($bundlePath) || $bundle[2] !== '_=' . hash_file('sha256', $bundlePath)
    || preg_match($allowedArgs, $bundle[2]) !== 1) {
    throw new RuntimeException('The CSS bundle URL must use its current hash in an allowed query parameter');
}

foreach ([$bundle[1], $source[1]] as $style) {
    $css = file_get_contents($root . '/public/css/' . $style);
    if ($css === false || preg_match_all('~url\("\.\./fonts/(bootstrap-icons\.woff2?)\?([^"]*)"\)~', $css, $fonts, PREG_SET_ORDER) !== 2
        || array_column($fonts, 1) !== ['bootstrap-icons.woff2', 'bootstrap-icons.woff']) {
        throw new RuntimeException($style . ' must load both cache-busted Bootstrap Icons fonts');
    }

    foreach ($fonts as [, $font, $args]) {
        if (preg_match('/^_=[a-f0-9]{32}$/D', $args) !== 1 || preg_match($allowedArgs, $args) !== 1) {
            throw new RuntimeException($style . ' font query is incompatible with Angie: ' . $font . '?' . $args);
        }
        if (!is_file($root . '/public/fonts/' . $font)) {
            throw new RuntimeException($style . ' refers to a missing font: ' . $font);
        }
    }

    echo "ok   $style serves both Bootstrap Icons fonts with allowed cache busters\n";
}

echo "ALL PASSED\n";
