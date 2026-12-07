# Звіт про виконання практичної роботи №7

Роботу виконано за варіантом №3 «Блог/CMS для статей» на основі Laravel-застосунку в каталозі [project8-9/blog](../../project8-9/blog/). Для всіх експериментів створено окрему локальну базу SQLite 3.51.2 у файлі `/tmp/lab7-blog.sqlite`. Її наповнено детермінованим сідером: 51 користувач, 20 тегів, 12 000 опублікованих і 200 видалених статей (по 240 опублікованих і 4 видалені статті на кожного з 50 авторів).

Усі експерименти виконано на ізольованій локальній SQLite-базі без використання production-бази Railway та без зміни файлу `.env`. Production працює на PostgreSQL, тому плани виконання для PostgreSQL окремо не перевірялися.

Сідер і логи запусків: [Lab7BenchmarkSeeder.php](../../project8-9/blog/database/seeders/Lab7BenchmarkSeeder.php), [docs/kpi/logs](logs/).

### Додана функціональність та відтворюваний seed

Щоб перевірити індексацію та продемонструвати підхід без N+1 на реальному функціоналі застосунку, до списку статей додано фільтрацію за автором і відображення кількості його опублікованих статей.

На бекенді `GET /api/posts` приймає необов'язковий параметр `author_id`, фільтрує записи за `posts.user_id` і поєднується з пошуком, фільтром за тегом та пагінацією. У відповідь додано інформацію про обраного автора `filter_author` і поле `author_posts_count`. Кількість опублікованих статей для унікальних авторів поточної сторінки підраховується одним агрегатним запитом із `GROUP BY user_id` з урахуванням SoftDeletes, що одразу запобігає появі N+1.

На фронтенді ім'я автора в картці та на сторінці статті стало клікабельним посиланням для перегляду всіх його статей. Поруч із іменем у картках списку відображається бейдж із кількістю статей, а над полем пошуку з'являється активний фільтр автора з кнопкою скидання.

Під час перевірки інтерфейсу на 12 000 статтях ендпоінт `GET /api/tags` завантажував усі пов'язані статті для кожного тегу й перевищував ліміт пам'яті PHP 128 МБ. Повне завантаження зв'язку замінено на підрахунок через `withCount`: у списку тегів замість масиву `posts` тепер повертається `posts_count`, а в детальному `GET /api/tags/{tag}` масив `posts` збережено. Фронтенд і всі тести залишаються сумісними з цією зміною.

Реалізація: [PostController.php](../../project8-9/blog/app/Http/Controllers/PostController.php), [PostService.php](../../project8-9/blog/app/Services/PostService.php), [PostResource.php](../../project8-9/blog/app/Http/Resources/PostResource.php), [TagController.php](../../project8-9/blog/app/Http/Controllers/TagController.php), [TagResource.php](../../project8-9/blog/app/Http/Resources/TagResource.php), [posts.js](../../project8-9/blog/resources/js/posts.js), [api.js](../../project8-9/blog/resources/js/api.js), [tags.js](../../project8-9/blog/resources/js/tags.js), [list.blade.php](../../project8-9/blog/resources/views/partials/posts/list.blade.php).

![Список статей у браузері з клікабельними авторами та підрахунком їхніх статей](images/lab7-ui-posts-list.png)

![Фільтрація списку статей у браузері за конкретним автором (author_01)](images/lab7-ui-author-filter.png)

Для відтворення експериментів «до/після» на одній і тій самій ізольованій базі додано дві Artisan-команди, які працюють лише локально з тимчасовим файлом і заборонені в production. Команда `php artisan lab7:seed` створює, мігрує та детерміновано наповнює `/tmp/lab7-blog.sqlite` (12 000 опублікованих і 200 видалених статей; після міграцій складений індекс уже присутній). Команда `php artisan lab7:clean` видаляє цю тимчасову базу після завершення всіх експериментів.

Послідовність відтворення порівняння «до/після» на одній базі й тому самому ендпоінті з каталогу `project8-9/blog`:

1. Створити ізольовану базу на 12 000 статей і вилучити складений індекс для стану «до»:

```bash
cd project8-9/blog
php artisan lab7:seed
sqlite3 /tmp/lab7-blog.sqlite "DROP INDEX IF EXISTS posts_user_deleted_created_id_idx; ANALYZE;"
```

2. Перевірити плани EXPLAIN і контрольний сценарій N+1 до індексу:

```bash
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=/tmp/lab7-blog.sqlite \
CACHE_STORE=array LAB7_BENCH_DB_PATH=/tmp/lab7-blog.sqlite \
php scripts/lab7_scenarios.php
```

3. Запустити локальний сервер в окремому терміналі:

```bash
APP_ENV=local APP_DEBUG=false DEV_AUTH_BYPASS=true \
DB_CONNECTION=sqlite DB_DATABASE=/tmp/lab7-blog.sqlite \
CACHE_STORE=file SESSION_DRIVER=array PHP_CLI_SERVER_WORKERS=4 \
php -S 127.0.0.1:8797 -t public
```

4. Виконати прогрів і тричі запустити навантажувальний тест для стану «до», фіксуючи результати кожного запуску:

```bash
ab -n 20 -c 5 -H "Accept: application/json" "http://127.0.0.1:8797/api/posts?author_id=2"
ab -n 200 -c 20 -H "Accept: application/json" "http://127.0.0.1:8797/api/posts?author_id=2"
```

5. Зупинити локальний сервер, створити складений індекс на тій самій базі для стану «після», повторити крок 2, після чого знову запустити сервер із кроку 3 і повторити крок 4:

```bash
sqlite3 /tmp/lab7-blog.sqlite "CREATE INDEX posts_user_deleted_created_id_idx ON posts (user_id, deleted_at, created_at, id); ANALYZE;"
```

6. Після завершення перевірки зупинити локальний сервер і видалити тимчасову базу:

```bash
php artisan lab7:clean
```

Команди та лог наповнення: [console.php](../../project8-9/blog/routes/console.php), [lab7-seed.txt](logs/lab7-seed.txt).

### Крок 1. Виміряти базовий час виконання «як є».

> Обгорніть виклик вашого спискового API-ендпоінта (api.php?resource=...) з практикуму №6 викликами microtime(true) і memory_get_peak_usage(true) до і після; запишіть отримані значення - це ваша базова лінія («до»).

Локальний middleware вимірює час виконання, пікову пам'ять і кількість SQL-запитів для `GET /api/posts?author_id=2` та записує їх у лог без зміни відповіді.

Після вилучення складеного індексу `(user_id, deleted_at, created_at, id)` і прогріву сервера 20 запитами базовий одиночний запит виконався за 11,4 мс із піковою пам'яттю 2 МБ, 6 SQL-запитами та статусом 200.

Реалізація та лог: [ProfilePostListing.php](../../project8-9/blog/app/Http/Middleware/ProfilePostListing.php), [profile-before.log](logs/profile-before.log).

### Крок 2. Провести навантажувальне тестування «як є».

> Запустіть ab -n 200 -c 20 на цей самий ендпоінт; зафіксуйте Requests per second, Time per request (mean) і Failed requests - це також частина базової лінії.

Тестування проведено локально на PHP-сервері з 4 воркерами та файловим кешем без складеного індексу `(user_id, deleted_at, created_at, id)`. Після прогріву 20 запитами виконано три запуски:

```bash
ab -n 200 -c 20 -H "Accept: application/json" "http://127.0.0.1:8797/api/posts?author_id=2"
```

У підсумковому рядку таблиці наведено медіану та середнє результатів трьох запусків Apache Bench, а не медіану окремих HTTP-запитів усередині одного запуску.

| Запуск до індексу | Лог | Document Length | Failed requests | Requests per second | Time per request (mean) |
|---|---|---:|---:|---:|---:|
| Run 1 | [ab-before-run1.txt](logs/ab-before-run1.txt) | 57 252 байт | 0 | 153.87 req/s | 129.977 мс |
| Run 2 (медіанний запуск) | [ab-before-run2.txt](logs/ab-before-run2.txt) | 57 252 байт | 0 | 148.48 req/s | 134.696 мс |
| Run 3 (на скріншоті) | [ab-before-run3.txt](logs/ab-before-run3.txt) | 57 252 байт | 0 | 138.19 req/s | 144.729 мс |
| Медіана / Середнє 3 запусків | | 57 252 байт | 0 | 148.48 / 146.85 req/s | 134.696 / 136.467 мс |

![Apache Bench ab -n 200 -c 20 до оптимізації (Run 3 у терміналі kitty: 138.19 req/s, 144.729 мс)](images/lab7-ab-before.png)

### Крок 3. Знайти вузьке місце - порахувати кількість SQL-запитів.

> Додайте лічильник викликів query()/execute() (наприклад, статичну змінну або обгортку над PDO) і виведіть, скільки SQL-запитів виконується на один виклик вашого ендпоінта; для сценарію вашого варіанта (розділ «20 варіантів завдання») це має показати проблему N+1.

У попередній реалізації `GET /api/posts` проблему N+1 для авторів і тегів уже було попереджено через eager loading. Нову для ЛР7 функціональність підрахунку статей авторів одразу реалізовано одним агрегатним запитом із `GROUP BY`, тому сторінка з 15 статтями виконує 5 SQL-запитів (підрахунок для пагінації, статті, автори, теги та груповий підрахунок статей авторів), а з фільтром за `author_id` додається перевірка автора, тобто 6 SQL-запитів.

Оскільки реальний ендпоінт одразу використовує оптимізований підхід, для порівняння підготовлено контрольний сценарій у бенчмарк-скрипті. На 15 статтях різних авторів наївний цикл із 15 окремими запитами `SELECT COUNT(*)` без індексу витрачає 40,6 мс.

Скрипт і лог: [lab7_scenarios.php](../../project8-9/blog/scripts/lab7_scenarios.php), [scenarios-before.json](logs/scenarios-before.json).

### Крок 4. Додати індекс на стовпець фільтрації вашого домену.

> Виконайте EXPLAIN для запиту з фільтром вашого варіанта до створення індексу, створіть CREATE INDEX ... на потрібний стовпець, повторіть EXPLAIN і порівняйте type/rows до і після.

Оскільки реальний запит ендпоінта фільтрує за автором, виключає видалені статті та сортує за датою створення й ідентифікатором, простий індекс по `user_id` замінено на складений:

```sql
CREATE INDEX posts_user_deleted_created_id_idx
ON posts (user_id, deleted_at, created_at, id);
```

Фактичні SQL-запити та їхні параметри зафіксовано через `DB::listen()` під час HTTP-виклику `GET /api/posts?author_id=2`, після чого для трьох запитів до таблиці `posts` виконано EXPLAIN QUERY PLAN.

| Реальний SQL-запит ендпоінта | План до індексу | План після індексу |
|---|---|---|
| `select count(*) as aggregate from "posts" where "user_id" = ? and "posts"."deleted_at" is null` | `SCAN posts` | `SEARCH posts USING COVERING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |
| `select * from "posts" where "user_id" = ? and "posts"."deleted_at" is null order by "created_at" desc, "id" desc limit 15 offset 0` | `SCAN posts`<br>`USE TEMP B-TREE FOR ORDER BY` | `SEARCH posts USING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |
| `select user_id, COUNT(*) as posts_count from "posts" where "user_id" in (?) and "posts"."deleted_at" is null group by "user_id"` | `SCAN posts` | `SEARCH posts USING COVERING INDEX posts_user_deleted_created_id_idx (user_id=? AND deleted_at=?)` |

У SQLite план виконання показує перехід від повного сканування таблиці й тимчасового сортування до індексного пошуку замість MySQL-полів `type` і `rows`. Для PostgreSQL план окремо не перевірявся і потребує власного EXPLAIN ANALYZE. Різниця у 85 байт між внутрішнім HTTP-викликом (57 167 байт) та Apache Bench (57 252 байт) виникає лише через довжину хоста в посиланнях пагінації (localhost проти 127.0.0.1:8797), причому в кожній парі «до/після» відповіді ідентичні.

Міграції та логи EXPLAIN: [2026_11_10_000000_index_posts_user_id.php](../../project8-9/blog/database/migrations/2026_11_10_000000_index_posts_user_id.php), [2026_11_13_000000_optimize_posts_author_listing_index.php](../../project8-9/blog/database/migrations/2026_11_13_000000_optimize_posts_author_listing_index.php), [http-explain-before.json](logs/http-explain-before.json), [http-explain-after.json](logs/http-explain-after.json), [explain-before.txt](logs/explain-before.txt), [explain-after.txt](logs/explain-after.txt).

![EXPLAIN QUERY PLAN у терміналі kitty до створення індексу](images/lab7-explain-before.png)

![EXPLAIN QUERY PLAN у терміналі kitty після створення складеного індексу](images/lab7-explain-after.png)

### Крок 5. Усунути N+1-запит.

> Перепишіть сценарій вашого варіанта так, щоб замість запиту в циклі виконувався один запит (GROUP BY, JOIN або одне агрегатне SELECT) - переконайтеся лічильником із кроку 3, що кількість запитів справді зменшилася.

Нову функціональність підрахунку статей авторів у `GET /api/posts` одразу реалізовано одним агрегатним запитом для унікальних авторів поточної сторінки замість циклу окремих `COUNT(*)`:

```sql
SELECT user_id, COUNT(*) AS posts_count
FROM posts
WHERE user_id IN (?, ?, ...) AND posts.deleted_at IS NULL
GROUP BY user_id
```

У контрольному бенчмарку на 15 статтях різних авторів порівняно наївну реалізацію (15 запитів) з оптимізованим груповим запитом (1 запит) за однакового результату підрахунку. Щоб не змішувати вплив `GROUP BY` та індексу, результати наведено окремо для бази без індексу й зі складеним індексом.

| Умова бази | Наївний цикл (15 запитів) | Груповий запит `GROUP BY` (1 запит) | Ефект лише `GROUP BY` | Статей в автора |
|---|---:|---:|---:|---:|
| Без індексу | 40.613 мс | 3.055 мс | 15 → 1 запит (×13.3 швидше) | 240 |
| Зі складеним індексом | 0.907 мс | 0.392 мс | 15 → 1 запит (×2.3 швидше) | 240 |

Коректність підрахунку та відсутність N+1 у реальному `GET /api/posts` підтверджено Feature-тестом із урахуванням пагінації, повторення авторів і SoftDeletes.

Тести та логи: [PostPerformanceTest.php](../../project8-9/blog/tests/Feature/PostPerformanceTest.php), [scenarios-before.json](logs/scenarios-before.json), [scenarios-after.json](logs/scenarios-after.json), [phpunit-post-performance.txt](logs/phpunit-post-performance.txt).

![Фактичні SQL-запити реального HTTP-виклику GET /api/posts?author_id=2 (HTTP 200, 6 SQL-запитів, один GROUP BY user_id)](images/lab7-http-sql-endpoint.png)

![Бенчмарк усунення N+1 та кешу listRecent у терміналі kitty](images/lab7-n-plus-1.png)

![Запуск автоматизованих тестів PostPerformanceTest у терміналі kitty](images/lab7-tests.png)

### Крок 6. Додати кешування «важкого» запиту вашого варіанта.

> Реалізуйте файловий кеш або APCu для агрегатного/спискового запиту вашого домену з розумним TTL (наприклад, 30–60 секунд); переконайтеся, що після зміни даних (додавання/редагування запису) кеш або інвалідується явно, або природно застаріває за TTL, а не показує назавжди застарілі дані.

Список останніх статей на `GET /api/posts/recent?limit=10` кешується на 45 секунд разом із авторами, тегами та кількістю статей автора. Після успішного коміту створення, редагування чи видалення збільшується ключ версії кешу, а при відкаті транзакції він не змінюється, що перевірено тестом.

У мікробенчмарку холодний виклик `listRecent(10)` виконав 4 SQL-запити за 4,7 мс, а теплий не звертався до бази й відпрацював за 0,07 мс. Навантажувальний тест `ab -n 200 -c 20` із файловим кешем для теплого `GET /api/posts/recent?limit=10` показав 284,8 req/s, середній час 70,2 мс і 0 помилок.

Логи: [scenarios-after.json](logs/scenarios-after.json), [ab-recent-cached.txt](logs/ab-recent-cached.txt).

### Крок 7. Повторно виміряти показники з кроків 1–2 після оптимізацій.

> Виконайте той самий профайлінг і той самий ab-тест на оптимізованому коді; зафіксуйте нові значення часу, пам'яті, Requests per second.

Після створення складеного індексу та прогріву 20 запитами повторено профайлінг і три запуски Apache Bench для того самого запиту `GET /api/posts?author_id=2`. Порівняння через `diff -q` підтвердило побайтово ідентичну відповідь до й після індексації.

Прогрітий одиночний запит виконався за 6,5 мс із піковою пам'яттю 2 МБ, 6 SQL-запитами та статусом 200.

| Запуск зі складеним індексом | Лог | Document Length | Failed requests | Requests per second | Time per request (mean) |
|---|---|---:|---:|---:|---:|
| Run 1 (медіанний запуск) | [ab-after-run1.txt](logs/ab-after-run1.txt) | 57 252 байт | 0 | 265.80 req/s | 75.245 мс |
| Run 2 | [ab-after-run2.txt](logs/ab-after-run2.txt) | 57 252 байт | 0 | 348.64 req/s | 57.365 мс |
| Run 3 | [ab-after-run3.txt](logs/ab-after-run3.txt) | 57 252 байт | 0 | 263.11 req/s | 76.014 мс |
| Медіана / Середнє 3 запусків | | 57 252 байт | 0 | 265.80 / 292.52 req/s | 75.245 / 69.541 мс |

Логи: [profile-after.log](logs/profile-after.log), окремий контрольний запуск для повного скріншота [ab-after-screenshot-run.txt](logs/ab-after-screenshot-run.txt) (321,9 req/s, 62,1 мс, 57 252 байт, 0 помилок).

![Apache Bench ab -n 200 -c 20 після оптимізації (окремий контрольний запуск у kitty: 321.92 req/s, 62.127 мс)](images/lab7-ab-after.png)

### Крок 8. Оформити короткий звіт «до / після».

> У README чи коментарі на початку скрипта зведіть у таблицю чи список: час виконання, кількість SQL-запитів, Requests per second - до оптимізацій і після; додайте одне речення пояснення причини різниці.

Зведені результати для `GET /api/posts?author_id=2` на тестовій базі з 12 000 опублікованих і 200 видалених статей (ідентична відповідь, 0 помилок):

| Показник | До оптимізації | Після оптимізації | Зміна |
|---|---:|---:|---:|
| Один прогрітий запит (час / пам'ять) | 11.440 мс / 2.00 МБ | 6.493 мс / 2.00 МБ | -43.2% часу |
| SQL-запитів на `GET /api/posts?author_id=2` | 6 | 6 | кількість запитів не зросла |
| `ab -n 200 -c 20`: Requests/sec (медіана / середнє 3 запусків) | 148.48 / 146.85 | 265.80 / 292.52 | +79.0% / +99.2% |
| `ab -n 200 -c 20`: Time per request, мс (медіана / середнє 3 запусків) | 134.696 / 136.467 | 75.245 / 69.541 | -44.1% / -49.0% |
| N+1 проти `GROUP BY` без індексу (15 авторів) | 15 SQL / 40.613 мс | 1 SQL / 3.055 мс | 15 → 1 (×13.3) |
| N+1 проти `GROUP BY` зі складеним індексом (15 авторів) | 15 SQL / 0.907 мс | 1 SQL / 0.392 мс | 15 → 1 (×2.3) |
| Кеш `listRecent(10)`: холодний проти теплого | 4 SQL / 4.666 мс | 0 SQL / 0.074 мс | 0 SQL у кеші |

Складений індекс `(user_id, deleted_at, created_at, id)` замінив повне сканування таблиці й тимчасове сортування на індексний пошук у реальних SQL-запитах `GET /api/posts?author_id=2`, що підвищило медіанну пропускну здатність трьох запусків `ab` на 79%, а агрегація `GROUP BY user_id` попередила появу N+1 під час додавання підрахунку статей автора (1 SQL-запит замість 15 у наївному підході).

Автоматизовані перевірки пройшли успішно: `php artisan test` виконала 49 тестів (506 перевірок), `npm test` пройшла 37 тестів, а збірка `npm run build` завершилася без помилок.
