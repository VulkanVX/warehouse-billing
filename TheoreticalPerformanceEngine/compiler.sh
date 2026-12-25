#!/bin/bash
set -euo pipefail
export TPE_HOME=$(python3 -B -c 'from lab import HOME;print(HOME)')
base=$TPE_HOME
mkdir -p "$base/results/compiler" "$base/pgo"
build(){
 local name=$1;shift
 cmake -S . -B "$base/$name" -DCMAKE_BUILD_TYPE=Release -DCMAKE_PREFIX_PATH="$base/deps/usr" "$@"
 cmake --build "$base/$name" -j3 --target tpe
}
build Native -DCMAKE_CXX_FLAGS=-march=native
build Lto -DCMAKE_INTERPROCEDURAL_OPTIMIZATION=ON
build Count -DTPE_ALLOCATIONS=ON
prof=$(mktemp -d "$base/pgo/trial.XXXXXXXX")
build Profile "-DCMAKE_CXX_FLAGS=-DTPE_TRAIN -fprofile-generate=$prof -fprofile-update=atomic -Wl,-u,__gcov_dump"
TRIAL=compiler python3 -Bu compiler.py train
test -n "$(find "$prof" -name '*http.cpp.gcda' -print -quit)"
build Profile "-DCMAKE_CXX_FLAGS=-DTPE_TRAIN -fprofile-use=$prof -fprofile-correction"
TRIAL=compiler python3 -Bu compiler.py compare 2>"$base/results/compiler/allocations.csv"
nm -S --size-sort --demangle "$base/Release/tpe" |grep -E 'tpe::(decode|.*::run|.*::post)' |tail -14 >"$base/results/compiler/symbols.txt" || true
