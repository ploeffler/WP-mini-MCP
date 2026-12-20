#!/usr/bin/env bash
# Baut dist/wp-mini-mcp.zip (Ordner wp-mini-mcp/ als Wurzel).
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist && rm -f dist/wp-mini-mcp.zip
zip -rq dist/wp-mini-mcp.zip wp-mini-mcp -x '*.DS_Store'
echo dist/wp-mini-mcp.zip
