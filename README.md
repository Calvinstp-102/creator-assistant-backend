# Creator Assistant: backend

API Laravel 13 (PHP 8.5, PostgreSQL 18). Kontrak: `../docs/openapi.yaml`.

Siapkan sekali: buat role `creator_assistant` serta DB `creator_assistant` dan `creator_assistant_test` milik role itu, salin `.env.example` ke `.env`, isi `DB_PASSWORD`, lalu:

    composer install
    php artisan key:generate
    php artisan migrate
    php artisan serve --port=8010

Uji dan lint:

    php artisan test
    composer lint
