# Kernaris NETOPIA

This repository is a public MIT Composer library. Keep merchant credentials, card data, customer data and client integration details outside Git, including test fixtures and CI logs. Use synthetic fixtures in CI and use an authorized NETOPIA sandbox for provider verification. Live payments require explicit approval.

Run `composer validate --strict` and `composer check` before handoff. Update the README when a public interface changes. Keep fixture results separate from provider sandbox evidence in the release notes.
