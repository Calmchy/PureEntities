<?php
// Build the plugin:  php -d phar.readonly=0 build.php
$out = __DIR__ . '/PureEntities-0.14.phar';
@unlink($out);
$phar = new Phar($out);
$phar->buildFromDirectory(__DIR__, '#^' . preg_quote(__DIR__, '#') . '/(plugin\.yml|LICENSE|src/|resources/)#');
$phar->setStub('<?php __HALT_COMPILER();');
echo "Built $out\n";
