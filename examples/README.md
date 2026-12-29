# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `shop.php` | A shop on plain PSR-15: choice, exposure, order, payment webhook, refund; then the same page without consent | No |

The script loads `vendor/autoload.php`, so a clean checkout needs dependencies
installed first:

```bash
make install
# or
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
```

Run with Docker:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/shop.php
```
