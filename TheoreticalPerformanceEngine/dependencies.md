# Build and platform manifest

The native build targets Ubuntu 24.04 x86-64. Prerequisites are Docker with Compose V2, Bash, GNU core utilities, Python 3.12 and these development packages. With an already configured package manager, install the missing prerequisites from the distribution before running the build.

```sh
sudo apt-get install g++ cmake make libcurl4-openssl-dev libpq-dev libssl-dev python3 zlib1g-dev
```

Versions used on the test host are below. The lab does not install system packages or change kernel settings.

| Dependency | Version |
|---|---|
| GCC / G++ | 13.3.0-6ubuntu2~24.04.1 |
| CMake / Make | 3.28.3-1build7 / 4.3-4.1build2 |
| libcurl4-openssl-dev | 8.5.0-2ubuntu10.16 |
| libpq-dev | 16.15-0ubuntu0.24.04.1 |
| libssl-dev | 3.0.13-0ubuntu3.16 |
| zlib1g-dev | 1:1.3.dfsg-3.1ubuntu2.3 |
| Python | 3.12.3-0ubuntu2.1 |
| Docker / Compose | 29.1.3 / 2.40.3 |
| PHP / PostgreSQL | 8.4.29 / 17.12 |

`build.sh` downloads pinned Ubuntu packages and extracts them to a private dependency directory. The native engine links SQLite and libevent statically. Python uses the OS SQLite library. Both report SQLite 3.45.1. If an Ubuntu update replaces an exact version, supply the matching files from an Ubuntu package archive under `$TPE_HOME/deps` and extract with `dpkg-deb -x` before building. Keep native binaries outside the repository.

```text
2d192e3f21ba4cb3d3c3adf35db95b608b842bcc4eb7f3601ea4006980b70f0f  libevent-dev_2.1.12-stable-9ubuntu2.3_amd64.deb
64062a6050a3f00902d6e4289f81ccc602343c71757a4ee5a60f438f8e3e292d  libsqlite3-dev_3.45.1-1ubuntu2.12_amd64.deb
5384b30b878b085e847fb50ca0af5a1fa740bb845c3e17b68e311098e87b366e  rapidjson-dev_1.1.0+dfsg2-7.2_all.deb
```

The parent project's composer.lock and Dockerfile remain in force. The parent still uses mutable tags. The following local image digests document the measured environment.

```text
postgres@sha256:b05ed042e6779f57c6a9b67eb475035c254a7ac8b6dfb1280491aa5bd83da3b8
debian@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
composer@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e
```
