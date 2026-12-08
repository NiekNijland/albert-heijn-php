# Contributing

Contributions are welcome. Before opening a pull request run `composer codestyle` (Rector, Pint, PHPStan level 8 with strict rules) and `composer test`; see [docs/testing.md](docs/testing.md).

- Include a regression test for every bug fix and update the Markdown examples when the public API changes.
- Follow the conventions in [AGENTS.md](AGENTS.md): `declare(strict_types=1)`, readonly value objects, one error type (`AhException`) with a `Reason`, no suppressions without a reason.
- Keep the wire details exact. The GraphQL documents in `Resource/Basket.php`, `Resource/FavoriteLists.php`, `Resource/Account.php` and `Resource/Products.php` are part of the contract: do not reformat field selections.
- `golden/` is shared with the Go and Rust ports and must stay byte-identical. Change it only for an intended change, with `composer golden`, and say so in the pull request.
- Never commit real names, addresses, account ids, tokens, cookies, receipts or credentials. Fixtures are sanitised public captures; keep them that way.
- Error messages must never contain credentials, response bodies, headers or URLs with secrets.
- Do not add comments that restate code, and no em-dashes in text.
