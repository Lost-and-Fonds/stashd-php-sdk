# Verify the minimal Input against published releases

This procedure verifies independent installation and the Input authoring path.
It does not test Core's external host, Vault adoption, host isolation or
durable recovery. HTTP authoring is outside this milestone.

## Release order

1. Review the [API packaging change](https://github.com/Lost-and-Fonds/plugin-api/pull/69).
   Verify `wit/`, `schema/` and `protocol/` against `v0.19.0` and run the
   API contract suite. Publish API tag `v0.19.1` on reviewed commit
   `48e8a1f82def769d919283c744b241daa02bda86`. If a different commit is tagged,
   update the SDK lock and exact provenance pin after checking the contract
   artifacts. Leave `v0.19.0` unchanged.
2. Resolve `stashd/plugin-api:0.19.1` from a clean Composer home with only the
   public Git repository. Verify the installed reference and the contract
   files. In the SDK checkout, rerun Composer validation, `check:contract`,
   `check:docs`, `lint`, `test:static` and `test`.
3. After SDK review and its release gates, publish `v0.4.0`. Then run the
   clean consumer check below. A candidate commit or temporary test tag
   does not count as a published-release install.

## Clean consumer check

Run from the SDK checkout, with its development dependencies installed for the
scripted host. Use 64-bit PHP 8.5 and Git:

```sh
fixture="$(mktemp -d)"
cp -p examples/minimal-input/{composer.json,stashd-plugin.json,input.php} "$fixture/"
COMPOSER_HOME="$fixture/composer-home" \
  composer --working-dir="$fixture" install --no-dev --no-interaction
composer --working-dir="$fixture" show --locked
STASHD_INPUT_FIXTURE="$fixture" vendor/bin/pest tests/MinimalInputTest.php
```

Check that only `stashd/php-sdk` `v0.4.0` and `stashd/plugin-api` `v0.19.1`
are installed, that lock references match both public tags, and that the API
contains `wit/`, `schema/` and `protocol/`. Use an environment without Git
URL rewrites, Composer repository overrides or cached vendor directories.
The installed executable runs with only the fixture's two release dependencies.

The executable must say hello, resolve its opaque source, submit a bounded
batch and resume from the accepted checkpoint in a fresh process. The
scripted host must see `00 ff 80 41` over the writer in two writes and receive
exactly the receipt it issued. An unknown Item must yield typed `not-found`.
