# __NAME__

A website made with [phpxe](https://github.com/acidtumbleweed/phpxe): HTML components in `pages/` and `components/`,
compiled ahead of time into `build/`, served by `public/index.php`.

```bash
composer install
composer build
php -S 127.0.0.1:8000 -t public public/index.php
```

- `pages/*.html`: one per page; `public/index.php` maps addresses to them and gives them their values.
- `components/*.html`: your own elements (`<layout>` is the frame every page uses).
- `public/`: what the web server shows (CSS, images, `index.php`; `.htaccess` sends every other address to it on Apache).

On a web server: upload everything but `storage/`, with `vendor/` and `build/` made (`composer install --no-dev`,
`composer build`), and point the site at `public/`.
