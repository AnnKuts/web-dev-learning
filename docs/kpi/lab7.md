# Звіт про виконання практичної роботи №7

Варіант №3 — блог/CMS для статей. Вимірювання виконано на застосунку [`project8-9/blog/`](../../project8-9/blog/) з окремою локальною базою SQLite 3.51.2 `/tmp/lab7-blog.sqlite`, згенерованою детермінованим сідером [`Lab7BenchmarkSeeder.php`](../../project8-9/blog/database/seeders/Lab7BenchmarkSeeder.php): 51 користувач (`devuser` + 50 авторів `author_01`..`author_50`), 20 тегів, 12 000 опублікованих статей (по 240 на автора) та 200 видалених через SoftDeletes (по 4 на автора). Production-база Railway (PostgreSQL) та `.env` не змінювалися; плани виконання для PostgreSQL локально не вимірювалися. Оригінальні текстові логи всіх запусків збережено в [`docs/kpi/logs/`](logs/).

### Додана функціональність та відтворюваний seed

- Фільтрація за автором (`GET /api/posts?author_id=`): у [`PostController.php`](../../project8-9/blog/app/Http/Controllers/PostController.php) додано валідований параметр `author_id` (`nullable|integer|min:1`), фільтрацію через `posts.user_id` зі збереженням `q`, `tag` і пагінації (`paginate(15)->withQueryString()`), а також поле `filter_author` у відповіді.
- Підрахунок статей автора без N+1: у [`PostService.php`](../../project8-9/blog/app/Services/PostService.php) додано `attachAuthorPostCounts()`, який одним запитом `GROUP BY user_id` (з урахуванням `SoftDeletes`) підраховує опубліковані статті для унікальних авторів поточної сторінки й повертає `author_posts_count` через [`PostResource.php`](../../project8-9/blog/app/Http/Resources/PostResource.php).
- Фронтенд: у [`posts.js`](../../project8-9/blog/resources/js/posts.js), [`api.js`](../../project8-9/blog/resources/js/api.js) та [`list.blade.php`](../../project8-9/blog/resources/views/partials/posts/list.blade.php) ім'я автора стало посиланням (`/?author_id=<id>`), поруч показується кількість статей автора (`240 статей`), а над пошуком — чип активного фільтра автора з кнопкою скидання.
- Виправлення `GET /api/tags` на 12 000 статтях: `Tag::with('posts')->paginate(15)` у [`TagController.php`](../../project8-9/blog/app/Http/Controllers/TagController.php) завантажував ~18 000 записів `Post` у пам'ять і перевищував ліміт 128 МБ. Запит замінено на `Tag::withCount('posts')->paginate(15)`: це свідома зміна контракту списку `GET /api/tags` (замість вкладеного масиву `posts` повертається `posts_count` у [`TagResource.php`](../../project8-9/blog/app/Http/Resources/TagResource.php); повний масив `posts` збережено в `GET /api/tags/{tag}`). Фронтенд ([`tags.js`](../../project8-9/blog/resources/js/tags.js)) та всі тести повністю сумісні.

![Список статей у браузері з клікабельними авторами та підрахунком їхніх статей](images/lab7-ui-posts-list.png)

![Фільтрація списку статей у браузері за конкретним автором (author_01)](images/lab7-ui-author-filter.png)

Відтворення ізольованої тестової БД (команди в [`routes/console.php`](../../project8-9/blog/routes/console.php), заборонені в `production`, лог [`lab7-seed.txt`](logs/lab7-seed.txt)):

```bash
cd project8-9/blog
php artisan lab7:seed   # створити, промігрувати й засіяти /tmp/lab7-blog.sqlite (12 000 + 200 статей)
php artisan lab7:clean  # видалити /tmp/lab7-blog.sqlite після експериментів
```

### Крок 1. Виміряти базовий час виконання «як є».

> Обгорніть виклик вашого спискового API-ендпоінта (api.php?resource=...) з практикуму №6 викликами microtime(true) і memory_get_peak_usage(true) до і після; запишіть отримані значення - це ваша базова лінія («до»).

Локальний middleware [`ProfilePostListing.php`](../../project8-9/blog/app/Http/Middleware/ProfilePostListing.php) вимірює `GET /api/posts?author_id=2` через `microtime(true)`, `memory_get_peak_usage(true)` та `DB::listen()` без зміни JSON-відповіді.

Базова лінія без індексу на `posts.user_id` після прогріву 20 запитами (SQLite 3.51.2, [`profile-before.log`](logs/profile-before.log)): час `11.440 мс`, пікова пам'ять `2 097 152 байт` (`2.00 МБ`), `6` SQL-запитів, статус `200`, розмір відповіді `57 252 байт`.

### Крок 2. Провести навантажувальне тестування «як є».

> Запустіть ab -n 200 -c 20 на цей самий ендпоінт; зафіксуйте Requests per second, Time per request (mean) і Failed requests - це також частина базової лінії.

Умови: локальний PHP-сервер (`PHP_CLI_SERVER_WORKERS=4`, `APP_ENV=local`, `DEV_AUTH_BYPASS=true`, `DB_CONNECTION=sqlite`, `DB_DATABASE=/tmp/lab7-blog.sqlite`, `CACHE_STORE=file`), без індексу на `posts.user_id`, прогрів 20 запитами, 3 запуски `ab -n 200 -c 20 -H "Accept: application/json" "http://127.0.0.1:8797/api/posts?author_id=2"`. У підсумковому рядку наведено медіану та середнє значень трьох запусків `ab` (не медіану окремих HTTP-запитів усередині одного запуску):

| Запуск (до індексу) | Лог | Document Length | Failed requests | Requests per second | Time per request (mean) |
|---|---|---:|---:|---:|---:|
| Run 1 | [`ab-before-run1.txt`](logs/ab-before-run1.txt) | 57 252 байт | 0 | 153.87 req/s | 129.977 мс |
| Run 2 (медіанний запуск) | [`ab-before-run2.txt`](logs/ab-before-run2.txt) | 57 252 байт | 0 | 148.48 req/s | 134.696 мс |
| Run 3 (на скріншоті) | [`ab-before-run3.txt`](logs/ab-before-run3.txt) | 57 252 байт | 0 | 138.19 req/s | 144.729 мс |
| Медіана / Середнє 3 запусків | — | 57 252 байт | 0 | 148.48 / 146.85 req/s | 134.696 / 136.467 мс |

![Apache Bench ab -n 200 -c 20 до оптимізації (Run 3 у терміналі kitty: 138.19 req/s, 144.729 мс)](images/lab7-ab-before.png)

### Крок 3. Знайти вузьке місце - порахувати кількість SQL-запитів.

> Додайте лічильник викликів query()/execute() (наприклад, статичну змінну або обгортку над PDO) і виведіть, скільки SQL-запитів виконується на один виклик вашого ендпоінта; для сценарію вашого варіанта (розділ «20 варіантів завдання») це має показати проблему N+1.

У реальному `GET /api/posts` збережено eager loading `with(['user', 'tags'])`: сторінка з 15 статтями виконує `5` SQL-запитів (пагінаційний `COUNT`, 15 статей, `users`, `tags`, `GROUP BY user_id` для `author_posts_count`), із `?author_id=2` — `6` SQL-запитів (+1 `SELECT` моделі `User`).

Для демонстрації N+1 варіанту №3 (окремий `COUNT` для кожної статті) у контрольованому скрипті [`scripts/lab7_scenarios.php`](../../project8-9/blog/scripts/lab7_scenarios.php) на 15 статтях 15 різних авторів наївний цикл виконує 15 запитів за `40.613 мс` без індексу (лог [`scenarios-before.json`](logs/scenarios-before.json)).

### Крок 4. Додати індекс на стовпець фільтрації вашого домену.

> Виконайте EXPLAIN для запиту з фільтром вашого варіанта до створення індексу, створіть CREATE INDEX ... на потрібний стовпець, повторіть EXPLAIN і порівняйте type/rows до і після.

Замість одностовпцевого індексу `posts_user_id_lab7_idx` із [`2026_11_10_000000_index_posts_user_id.php`](../../project8-9/blog/database/migrations/2026_11_10_000000_index_posts_user_id.php) додано міграцію [`2026_11_13_000000_optimize_posts_author_listing_index.php`](../../project8-9/blog/database/migrations/2026_11_13_000000_optimize_posts_author_listing_index.php) зі складеним індексом (одностовпцевий дубль видаляється, оскільки `user_id` є лівим префіксом):

```sql
CREATE INDEX posts_user_deleted_created_id_idx
ON posts (user_id, deleted_at, created_at, id);
```

`EXPLAIN QUERY PLAN` (SQLite 3.51.2, логи [`explain-before.txt`](logs/explain-before.txt) та [`explain-after.txt`](logs/explain-after.txt)) на трьох реальних SQL-запитах до `posts`, які генерує `GET /api/posts?author_id=2`:

| Реальний SQL-запит ендпоїнта | План ДО індексу | План ПІСЛЯ індексу |
|---|---|---|
| `select count(*) as aggregate from "posts" where "user_id" = ? and "posts"."deleted_at" is null` | `SCAN posts` | `SEARCH posts USING COVERING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |
| `select * from "posts" where "user_id" = ? and "posts"."deleted_at" is null order by "created_at" desc, "id" desc limit 15 offset 0` | `SCAN posts`<br>`USE TEMP B-TREE FOR ORDER BY` | `SEARCH posts USING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |
| `select user_id, COUNT(*) as posts_count from "posts" where "user_id" in (?) and "posts"."deleted_at" is null group by "user_id"` | `SCAN posts` | `SEARCH posts USING COVERING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |

У SQLite `EXPLAIN QUERY PLAN` виводить `SCAN` / `SEARCH ... USING [COVERING] INDEX` замість MySQL-полів `type/rows`. Для production-БД PostgreSQL план виконання не перевірявся й потребує окремого `EXPLAIN ANALYZE` у PostgreSQL.

![EXPLAIN QUERY PLAN у терміналі kitty до створення індексу](images/lab7-explain-before.png)

![EXPLAIN QUERY PLAN у терміналі kitty після створення складеного індексу](images/lab7-explain-after.png)

### Крок 5. Усунути N+1-запит.

> Перепишіть сценарій вашого варіанта так, щоб замість запиту в циклі виконувався один запит (GROUP BY, JOIN або одне агрегатне SELECT) - переконайтеся лічильником із кроку 3, що кількість запитів справді зменшилася.

У [`PostService::attachAuthorPostCounts()`](../../project8-9/blog/app/Services/PostService.php) замість `N` окремих `COUNT(*)` виконується один агрегатний запит для унікальних авторів сторінки:

```sql
SELECT user_id, COUNT(*) AS posts_count
FROM posts
WHERE user_id IN (?, ?, ...) AND posts.deleted_at IS NULL
GROUP BY user_id
```

Контрольоване порівняння [`scripts/lab7_scenarios.php`](../../project8-9/blog/scripts/lab7_scenarios.php) на 15 статтях 15 різних авторів (SQLite 3.51.2, [`scenarios-before.json`](logs/scenarios-before.json), [`scenarios-after.json`](logs/scenarios-after.json)), окремо без індексу та зі складеним індексом:

| Умова БД | Наївний цикл (15 запитів) | `GROUP BY user_id` (1 запит) | Ефект лише `GROUP BY` | Значення (`author_posts_count`) |
|---|---:|---:|---:|---:|
| Без індексу | 40.613 мс | 3.055 мс | 15 → 1 запит (×13.3 швидше) | 240 (`counts_match_naive=true`) |
| Зі складеним індексом | 0.907 мс | 0.392 мс | 15 → 1 запит (×2.3 швидше) | 240 (`counts_match_naive=true`) |

Feature-тест `test_posts_index_counts_author_posts_with_single_group_by_query_without_n_plus_1` у [`PostPerformanceTest.php`](../../project8-9/blog/tests/Feature/PostPerformanceTest.php) перевіряє на реальному `GET /api/posts`, що виконується `<= 5` SQL-запитів, рівно `1` запит із `GROUP BY` по `posts`, а підрахунок коректний із пагінацією, повторенням авторів і `SoftDeletes` (лог [`phpunit-post-performance.txt`](logs/phpunit-post-performance.txt)).

![Бенчмарк усунення N+1 та кешу listRecent у терміналі kitty](images/lab7-n-plus-1.png)

![Запуск автоматизованих тестів PostPerformanceTest у терміналі kitty](images/lab7-tests.png)

### Крок 6. Додати кешування «важкого» запиту вашого варіанта.

> Реалізуйте файловий кеш або APCu для агрегатного/спискового запиту вашого домену з розумним TTL (наприклад, 30–60 секунд); переконайтеся, що після зміни даних (додавання/редагування запису) кеш або інвалідується явно, або природно застаріває за TTL, а не показує назавжди застарілі дані.

`PostService::listRecent($limit)` (`GET /api/posts/recent?limit=10`) кешує останні статті з `user`, `tags` та `author_posts_count` на 45 с. Після коміту створення, редагування чи видалення (`DB::afterCommit`) інкрементується ключ версії `recent_posts:version` (при rollback версія не змінюється — перевірено тестами в [`PostPerformanceTest.php`](../../project8-9/blog/tests/Feature/PostPerformanceTest.php)).

Результати на 12 200 рядках (SQLite 3.51.2):
- Мікробенчмарк `listRecent(10)` (`CACHE_STORE=array`, [`scenarios-after.json`](logs/scenarios-after.json)): холодний виклик — `4` SQL, `4.666 мс`; теплий — `0` SQL, `0.074 мс`.
- Тест `ab -n 200 -c 20` на теплий `GET /api/posts/recent?limit=10` (`CACHE_STORE=file`, [`ab-recent-cached.txt`](logs/ab-recent-cached.txt)): `284.84` req/s, `70.215 мс`, `0` помилок, `37 623 байт`.

### Крок 7. Повторно виміряти показники з кроків 1–2 після оптимізацій.

> Виконайте той самий профайлінг і той самий ab-тест на оптимізованому коді; зафіксуйте нові значення часу, пам'яті, Requests per second.

Після створення складеного індексу в тій самій БД `/tmp/lab7-blog.sqlite` та прогріву 20 запитами повторено ті самі вимірювання на `GET /api/posts?author_id=2` (`diff -q` підтвердив ідентичний JSON `57 252 байт`):

- Профайлер ([`profile-after.log`](logs/profile-after.log)): `6.493 мс`, пікова пам'ять `2 097 152 байт` (`2.00 МБ`), `6` SQL-запитів, статус `200`.

| Запуск (зі складеним індексом) | Лог | Document Length | Failed requests | Requests per second | Time per request (mean) |
|---|---|---:|---:|---:|---:|
| Run 1 (медіанний запуск) | [`ab-after-run1.txt`](logs/ab-after-run1.txt) | 57 252 байт | 0 | 265.80 req/s | 75.245 мс |
| Run 2 | [`ab-after-run2.txt`](logs/ab-after-run2.txt) | 57 252 байт | 0 | 348.64 req/s | 57.365 мс |
| Run 3 (на скріншоті) | [`ab-after-run3.txt`](logs/ab-after-run3.txt) | 57 252 байт | 0 | 263.11 req/s | 76.014 мс |
| Медіана / Середнє 3 запусків | — | 57 252 байт | 0 | 265.80 / 292.52 req/s | 75.245 / 69.541 мс |

![Apache Bench ab -n 200 -c 20 після оптимізації (Run 3 у терміналі kitty: 263.11 req/s, 76.014 мс)](images/lab7-ab-after.png)

### Крок 8. Оформити короткий звіт «до / після».

> У README чи коментарі на початку скрипта зведіть у таблицю чи список: час виконання, кількість SQL-запитів, Requests per second - до оптимізацій і після; додайте одне речення пояснення причини різниці.

Зведення для SQLite 3.51.2 (12 000 опублікованих + 200 soft-deleted статей, `GET /api/posts?author_id=2`, ідентична відповідь `57 252 байт`, `0` помилок):

| Показник | До оптимізації | Після оптимізації | Зміна |
|---|---:|---:|---:|
| Один прогрітий запит (`ProfilePostListing`), мс / пам'ять | 11.440 мс / 2.00 МБ | 6.493 мс / 2.00 МБ | -43.2% часу |
| SQL-запитів на `GET /api/posts?author_id=2` | 6 | 6 | O(1), без N+1 |
| `ab -n 200 -c 20`: Requests/sec (медіана / середнє 3 запусків) | 148.48 / 146.85 | 265.80 / 292.52 | +79.0% / +99.2% |
| `ab -n 200 -c 20`: Time per request, мс (медіана / середнє 3 запусків) | 134.696 / 136.467 | 75.245 / 69.541 | -44.1% / -49.0% |
| N+1 → `GROUP BY` (без індексу, 15 авторів) | 15 SQL / 40.613 мс | 1 SQL / 3.055 мс | 15 → 1 (×13.3) |
| N+1 → `GROUP BY` (зі складеним індексом, 15 авторів) | 15 SQL / 0.907 мс | 1 SQL / 0.392 мс | 15 → 1 (×2.3) |
| Кеш `listRecent(10)` (`CACHE_STORE=array`): холодний → теплий | 4 SQL / 4.666 мс | 0 SQL / 0.074 мс | 0 SQL у кеші |

Складений індекс `(user_id, deleted_at, created_at, id)` замінив `SCAN posts` і `USE TEMP B-TREE FOR ORDER BY` на пошук за індексом (`SEARCH ... USING [COVERING] INDEX`) у реальних SQL-запитах `GET /api/posts?author_id=2`, що підвищило медіанну пропускну здатність 3 запусків `ab` на +79.0%, а агрегація `GROUP BY user_id` прибрала N+1 у підрахунку статей автора (15 → 1 SQL-запит).

Автоматизовані перевірки: `php artisan test` — 49 passed (506 assertions), `npm test` — 37 passed (6 файлів Vitest), `npm run build` — успішно.
