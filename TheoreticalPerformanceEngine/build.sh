#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
base=${TPE_HOME:-"$(cd ../.. && pwd)/.tpe-local"}
mkdir -p "$base"/{deps,results}
if [[ ! -e "$base/deps/usr/include/rapidjson/document.h" || ! -e "$base/deps/usr/lib/x86_64-linux-gnu/libevent.a" || ! -e "$base/deps/usr/lib/x86_64-linux-gnu/libsqlite3.a" ]]; then
 (cd "$base/deps"
 apt-get download libevent-dev=2.1.12-stable-9ubuntu2.3 rapidjson-dev=1.1.0+dfsg2-7.2 libsqlite3-dev=3.45.1-1ubuntu2.12
 for f in *.deb; do dpkg-deb -x "$f" .; done)
fi
mode=${1:-Release}
cmake -S . -B "$base/$mode" -DCMAKE_BUILD_TYPE="$mode" -DCMAKE_PREFIX_PATH="$base/deps/usr" "${@:2}"
cmake --build "$base/$mode" -j4
