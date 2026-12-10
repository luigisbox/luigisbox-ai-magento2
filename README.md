# Luigi's Box AI for Magento 2

Keeps a [Luigi's Box AI](https://www.luigisbox.com) catalog in sync with a Magento 2.4 shop.

This repository holds the released versions only. It does not accept issues or pull requests:
for help, contact Luigi's Box support.

## Installation

With Composer, from the shop's root:

```bash
composer require luigisbox/luigisbox-ai-magento2
php bin/magento module:enable LuigisboxAi_Integration
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento cache:flush
```

In production mode, also run `php bin/magento setup:static-content:deploy` before flushing the cache.

To upgrade, run `composer update luigisbox/luigisbox-ai-magento2` and the same `bin/magento`
commands.

Without Composer, download the ZIP of a release tag, unpack it into
`app/code/LuigisboxAi/Integration`, so that `app/code/LuigisboxAi/Integration/registration.php`
exists, and run the same `bin/magento` commands.

Then enter the connection settings Luigi's Box provides in
*Stores → Configuration → Luigi's Box AI → Synchronization*. The
[Luigi's Box AI documentation](https://docs.luigisbox.ai) describes the settings and the
*Synchronization status* page.

## License

Luigi's Box Commercial Source License, see [LICENSE.md](LICENSE.md). Use of the extension
requires a commercial agreement with Luigi's Box.
