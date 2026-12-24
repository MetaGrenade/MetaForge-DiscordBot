#!/usr/bin/env bash
# Composer reads only the composer.json at the root of a repository, and the package is in laravel/. Both have to ask for the same.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

php -r '
$root = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
$package = json_decode(file_get_contents("laravel/composer.json"), true, flags: JSON_THROW_ON_ERROR);
foreach (["name", "description", "license", "require", "extra"] as $key) {
    if ($root[$key] !== $package[$key]) {
        fwrite(STDERR, "composer.json and laravel/composer.json differ in \"$key\".\n");
        exit(1);
    }
}
'
echo "composer.json matches laravel/composer.json"
