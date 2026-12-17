#!/bin/sh
# Builds the archive that Plesk installs: plesk bin extension --install <archive>
set -eu
cd "$(dirname "$0")/.."
version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' meta.xml)
mkdir -p dist
archive="dist/esapanel-plesk-windows-$version.zip"
rm -f "$archive"
zip -qr "$archive" meta.xml htdocs plib _meta LICENSE -x "*/.gitkeep"
echo "$archive"
