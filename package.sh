#!/bin/sh
# Makes dist/DomainExpiry-<version>.zip with the folder Kanboard expects.
set -e
cd "$(dirname "$0")"
version=$(sed -n "s/.*return '\([0-9.]*\)';/\1/p" Plugin.php | head -1)
rm -rf dist
mkdir -p dist/DomainExpiry
cp -R Plugin.php Action Lookup Model Template Locale LICENSE README.md CHANGELOG.md dist/DomainExpiry/
cd dist
zip -qr "DomainExpiry-$version.zip" DomainExpiry
rm -r DomainExpiry
echo "dist/DomainExpiry-$version.zip"
