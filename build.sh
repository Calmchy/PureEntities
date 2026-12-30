#!/usr/bin/env nix-shell
#!nix-shell -i bash -p php
set -euo pipefail
cd "$(dirname "$0")"

php -d phar.readonly=0 build.php

# use a SHA-1 signature, same as the .phar I gave you
php -d phar.readonly=0 -r 'foreach (glob("PureEntities-*.phar") as $f) (new Phar($f))->setSignatureAlgorithm(Phar::SHA1);'
