# Kernaris NETOPIA

This repository is a public MIT Composer library. Keep merchant credentials, card data, customer data and client integration details outside Git, including test fixtures and CI logs. Use synthetic fixtures in CI and use an authorized NETOPIA sandbox for provider verification. Live payments require explicit approval.

Use the WebServCo component skeleton's complete Composer scripts and shared rules as provided. The PHPCS configuration adds the Kernaris namespace mapping. Run `composer validate --strict`, `composer check`, `composer check:skeleton`, and `composer test` before handoff. Keep fixture results separate from provider sandbox evidence in the release notes.
