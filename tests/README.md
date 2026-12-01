# Tests

Tests of the SDK. They are not part of the package: `.gitattributes` leaves `tests/` out of the Composer dist package.

- `sdk_test.php` runs the callback checks of `src/MiaPosSdk.php` (`formSignStringByResult()`, `verifySignature()`, `verifySignatureWithKey()`, `getPublicKey()`) with a stubbed API client (`stubs/`) that returns the test public key.
- `net_test.php` runs the HTTP clients of `src/` against a local fake API (`fake_server.php` on 127.0.0.1:8099): the payment id is encoded in the URL, and a request to a server that does not answer ends after about 10 seconds. This part takes about 20 seconds.
- `examples_test.php` serves a temporary copy of `src/` and `examples/` with `php -S` on 127.0.0.1:8098 and checks what the examples answer when the MIA POS API cannot be reached: a generic text with the right HTTP status, the details in the PHP error log, no second key fetch within a minute, and a callback with a field MIA POS does not sign refused and logged as an error. With the test key cached, a signed SUCCESS callback must get a real HTTP 503 when the API cannot be reached and when the fake API shows the payment not finished yet: the server runs with output buffering off, so anything the example printed before its answer would leave the status at 200.

## Running

From the repository root, on PHP 7.2 and 8.3, without network access (the examples must not reach the MIA POS API):

```sh
docker run --rm --network none -v "$PWD":/m:ro php:7.2-cli sh /m/tests/run.sh /m
docker run --rm --network none -v "$PWD":/m:ro php:8.3-cli sh /m/tests/run.sh /m
```

To run these tests against the SDK of an older commit, check that commit out and pass its tree: `git worktree add /tmp/old <commit>`, then `sh tests/run.sh /tmp/old`. An archive made with `git archive` does not do: it leaves `tests/` and `examples/` out.

The last line is `ALL PASSED` and the exit code is 0 when every check passes; a failed check is printed as a `FAIL` line with what was expected.

## Data

All data is synthetic. The RSA keys that sign the test callbacks are generated for each run in a temporary directory and removed after it; no key or credential is stored in the repository. The fake API and the examples server listen on the loopback interface only.
