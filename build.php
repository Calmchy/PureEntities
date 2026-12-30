<?php
// Build the plugin:  php -d phar.readonly=0 build.php
preg_match('/^version:\s*(\S+)/m', file_get_contents(__DIR__ . '/plugin.yml'), $m);
$out = __DIR__ . '/PureEntities-' . $m[1] . '.phar';
@unlink($out);
$phar = new Phar($out);
$phar->buildFromDirectory(__DIR__, '#^' . preg_quote(__DIR__, '#') . '/(plugin\.yml|LICENSE|src/|resources/)#');
$phar->setStub('<?php __HALT_COMPILER();');
echo "Built $out\n";
