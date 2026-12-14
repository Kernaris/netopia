# Kernaris NETOPIA

Accept payments through NETOPIA's hosted checkout. This PHP library starts payments, looks up their status, and verifies payment notifications.

## Install

Requires PHP 8.4 or newer.

```sh
composer require kernaris/netopia
```

## How it works

1. Configure the client with your NETOPIA API key, POS signature, and notification verification key. The client starts in sandbox mode.
2. Start a payment, save the returned transaction ID, and redirect the customer to NETOPIA's checkout URL.
3. Verify the notification and check the payment status, order ID, amount, and currency before fulfilling the order.

See the full PHP example with Guzzle and notification handling. [Integration guide](https://github.com/Kernaris/netopia/blob/main/docs/usage.md)

## Credits

- **Radu Maier and WebServCo** for the [component skeleton](https://github.com/webservco/component-skeleton), [component-common](https://packagist.org/packages/webservco/component-common) and [coding standards](https://packagist.org/packages/webservco/coding-standards). The repository starts from the original component skeleton history.
- **NETOPIA Payments** for the payments service, specification and public SDK used as a reference. [NETOPIA API specification](https://secure.sandbox.netopia-payments.com/spec) · [NETOPIA PHP SDK](https://packagist.org/packages/netopia/payment2)
- **PHP-FIG** for the [PSR-7](https://www.php-fig.org/psr/psr-7/), [PSR-17](https://www.php-fig.org/psr/psr-17/) and [PSR-18](https://www.php-fig.org/psr/psr-18/) interfaces. **Neuman Vong, Anant Narayanan and contributors** for [PHP-JWT](https://packagist.org/packages/firebase/php-jwt).
- **Tooling maintainers and contributors** for [PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer), [Slevomat Coding Standard](https://github.com/slevomat/coding-standard), the [Composer installer](https://github.com/PHPCSStandards/composer-installer), [PHPStan](https://github.com/phpstan/phpstan), [PHPUnit](https://github.com/sebastianbergmann/phpunit) and [Guzzle PSR-7](https://github.com/guzzle/psr7).
- **Project layout and analysis tooling** from PDS Skeleton, PHP Parallel Lint, PHPMD, Psalm and Phan. [PDS Skeleton](https://github.com/php-pds/skeleton) · [PHP Parallel Lint](https://github.com/php-parallel-lint/PHP-Parallel-Lint) · [PHPMD](https://github.com/phpmd/phpmd) · [Psalm](https://github.com/vimeo/psalm) · [Phan](https://github.com/phan/phan)

## License

MIT. The license includes the original WebServCo copyright notice. [LICENSE.md](LICENSE.md)
