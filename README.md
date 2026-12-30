# IUMS API

REST API Laravel untuk IUMS. Cara menjalankan ada di [README utama](../README.md), desain di [docs/ARSITEKTUR.md](../docs/ARSITEKTUR.md).

- Rute: `routes/api.php` (prefix `/api/v1`), daftar lengkap lewat `php artisan route:list`
- Aturan bisnis: `app/Services`, cakupan unit: `app/Support/UnitAccess.php`
- Perintah terjadwal: `iums:daily`, `iums:event-reminders`, `iums:backup`
