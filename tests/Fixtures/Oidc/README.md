# Test keys

`rsa.pem`, `rsa-other.pem` and `ec.pem` are throw-away private keys made for the tests of signing in through OIDC. They protect
nothing: the fake provider in `tests/Concerns/FakesOidcProvider.php` signs ID tokens with them, and the app is given the matching
public keys. `rsa-other.pem` stands for an attacker's key. Never use them anywhere else.
