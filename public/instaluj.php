<?php

/*
 * Instalator nowego klubu, krok 0 (10.12.2026): zapisuje plik .env z danych podanych w przeglądarce,
 * żeby administrator nie edytował go w menedżerze plików. Działa bez Laravela (bez .env aplikacja nie wystartuje).
 *
 * Działa tylko, dopóki nie ma pliku .env. Potem pokazuje jedynie postęp instalacji i link do kreatora /instalacja
 * (klub, nazwa gry, barwy, konto admina). Migracje i dane startowe robi cron (narzedzia/instaluj-na-serwerze.sh)
 * w ciągu minuty od zapisu .env. Opis: docs/NOWY-KLUB.md.
 */

declare(strict_types=1);

$app = dirname(__DIR__);
$envPath = $app.'/.env';
$template = is_file($app.'/narzedzia/env-serwer.txt') ? $app.'/narzedzia/env-serwer.txt' : $app.'/.env.example';
$seeded = is_file($app.'/storage/framework/dane-startowe-zrobione');

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/** Wartość do .env: zwykła bez cudzysłowów, inaczej w apostrofach (bez podstawiania ${…}). */
function envValue(string $value): string
{
    if ($value === '' || preg_match('/^[A-Za-z0-9_.:\/@+-]+$/', $value)) {
        return $value;
    }
    if (! str_contains($value, "'")) {
        return "'".$value."'";
    }

    return '"'.addcslashes($value, "\"\\\$").'"';
}

/** @param array<string, string> $values */
function fillEnv(string $text, array $values): string
{
    foreach ($values as $key => $value) {
        $line = $key.'='.envValue($value);
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';
        $text = preg_match($pattern, $text) ? (string) preg_replace_callback($pattern, fn () => $line, $text) : rtrim($text)."\n".$line."\n";
    }

    return $text;
}

$errors = [];
$scheme = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
$host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$form = [
    'url' => $scheme.'://'.$host,
    'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => '', 'db_pass' => '',
    'mail_host' => '', 'mail_port' => '465', 'mail_user' => '', 'mail_pass' => '',
];

if (! is_file($envPath) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach (array_keys($form) as $key) {
        $form[$key] = trim((string) ($_POST[$key] ?? ''));
    }
    $form['url'] = rtrim($form['url'], '/');

    if (! filter_var($form['url'], FILTER_VALIDATE_URL) || ! preg_match('#^https?://#', $form['url'])) {
        $errors[] = 'Adres strony musi zaczynać się od https:// (np. https://typer-klubu.pl).';
    }
    foreach (['db_host' => 'serwer bazy', 'db_name' => 'nazwa bazy', 'db_user' => 'użytkownik bazy'] as $key => $label) {
        if ($form[$key] === '') {
            $errors[] = 'Uzupełnij: '.$label.'.';
        }
    }
    if ($form['mail_host'] !== '' && ! filter_var($form['mail_user'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Adres skrzynki pocztowej jest niepoprawny.';
    }
    if ($errors === []) {
        try {
            new PDO('mysql:host='.$form['db_host'].';port='.((int) $form['db_port'] ?: 3306).';dbname='.$form['db_name'].';charset=utf8mb4',
                $form['db_user'], $form['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        } catch (Throwable $e) {
            $errors[] = 'Nie mogę połączyć się z bazą: sprawdź serwer, nazwę bazy, użytkownika i hasło. ('.$e->getMessage().')';
        }
    }
    if ($errors === [] && ! is_file($template)) {
        $errors[] = 'Brak wzoru pliku (narzedzia/env-serwer.txt). Wgraj pełną paczkę.';
    }

    if ($errors === []) {
        $mail = $form['mail_host'] !== '';
        $text = fillEnv((string) file_get_contents($template), [
            'APP_NAME' => 'Typer',
            'CLUB_NEW_INSTALL' => 'true',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_URL' => $form['url'],
            'SESSION_SECURE_COOKIE' => str_starts_with($form['url'], 'https://') ? 'true' : 'false',
            'DB_HOST' => $form['db_host'],
            'DB_PORT' => (string) ((int) $form['db_port'] ?: 3306),
            'DB_DATABASE' => $form['db_name'],
            'DB_USERNAME' => $form['db_user'],
            'DB_PASSWORD' => $form['db_pass'],
            'MAIL_MAILER' => $mail ? 'smtp' : 'log',
            'MAIL_HOST' => $form['mail_host'],
            'MAIL_PORT' => $form['mail_port'] ?: '465',
            'MAIL_USERNAME' => $form['mail_user'],
            'MAIL_PASSWORD' => $form['mail_pass'],
            'MAIL_FROM_ADDRESS' => $mail ? $form['mail_user'] : 'noreply@'.(parse_url($form['url'], PHP_URL_HOST) ?: 'localhost'),
            'VAPID_SUBJECT' => 'mailto:'.($mail ? $form['mail_user'] : 'noreply@'.(parse_url($form['url'], PHP_URL_HOST) ?: 'localhost')),
        ]);
        $text = (string) preg_replace('/^(# Wzor pliku .env.*\n)(#.*\n)*/m', "# Plik zapisany przez instalator (public/instaluj.php) ".date('Y-m-d H:i').".\n", $text, 1);

        // Tryb „x”: zapis tylko, gdy pliku jeszcze nie ma (dwa formularze naraz nie nadpiszą się nawzajem).
        $handle = @fopen($envPath, 'x');
        if ($handle === false) {
            $errors[] = 'Nie mogę zapisać pliku .env w folderze aplikacji (albo ktoś właśnie go zapisał). Odśwież stronę.';
        } else {
            fwrite($handle, $text);
            fclose($handle);
            @chmod($envPath, 0644);
            header('Location: '.strtok((string) ($_SERVER['REQUEST_URI'] ?? '/instaluj.php'), '?'));
            exit;
        }
    }
}

$state = ! is_file($envPath) ? 'form' : ($seeded ? 'done' : 'wait');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php if ($state === 'wait') { ?><meta http-equiv="refresh" content="15"><?php } ?>
    <title>Instalacja gry</title>
    <style>
        *{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f5f9;color:#1c2433}
        main{max-width:34rem;margin:0 auto;padding:2.5rem 1rem}h1{font-size:1.6rem;margin:0 0 .25rem}h2{font-size:1rem;margin:1.5rem 0 .5rem}
        p{margin:.25rem 0 1rem;color:#566173}.card{background:#fff;border:1px solid #dfe4ec;border-radius:1rem;padding:1.25rem 1.25rem 1.5rem}
        label{display:block;font-size:.875rem;font-weight:600;margin:.75rem 0 .25rem}input{width:100%;padding:.6rem .75rem;border:1px solid #dfe4ec;border-radius:.6rem;font:inherit}
        .row{display:grid;grid-template-columns:1fr 7rem;gap:.75rem}.hint{font-size:.8rem;color:#566173;margin:.25rem 0 0}
        button,.btn{display:inline-block;margin-top:1.25rem;padding:.7rem 1.2rem;border:0;border-radius:.7rem;background:#0b4ea2;color:#fff;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}
        .err{background:#fff1eb;border:1px solid #f5c2a8;color:#9a3412;border-radius:.7rem;padding:.75rem 1rem;margin-bottom:1rem}.err li{margin:.15rem 0}
        .ok{background:#ecfdf3;border:1px solid #a7e3bf;color:#1a7f45;border-radius:.7rem;padding:.75rem 1rem}
    </style>
</head>
<body>
<main>
    <h1>Instalacja gry</h1>
<?php if ($state === 'form') { ?>
    <p>Krok 1 z 2: adres strony, baza danych i poczta. Dane zapiszą się w pliku <code>.env</code> na serwerze. W kroku 2 ustawisz klub, nazwę gry, barwy i swoje konto.</p>
    <?php if ($errors !== []) { ?>
        <div class="err"><ul><?php foreach ($errors as $error) { ?><li><?= h($error) ?></li><?php } ?></ul></div>
    <?php } ?>
    <form method="post" class="card" autocomplete="off">
        <label for="url">Adres strony</label>
        <input id="url" name="url" type="url" required value="<?= h($form['url']) ?>" placeholder="https://typer-klubu.pl">
        <p class="hint">Z https, bez ukośnika na końcu.</p>

        <h2>Baza danych MySQL</h2>
        <div class="row">
            <div><label for="db_host">Serwer</label><input id="db_host" name="db_host" required value="<?= h($form['db_host']) ?>"></div>
            <div><label for="db_port">Port</label><input id="db_port" name="db_port" inputmode="numeric" value="<?= h($form['db_port']) ?>"></div>
        </div>
        <label for="db_name">Nazwa bazy</label><input id="db_name" name="db_name" required value="<?= h($form['db_name']) ?>">
        <label for="db_user">Użytkownik</label><input id="db_user" name="db_user" required value="<?= h($form['db_user']) ?>">
        <label for="db_pass">Hasło</label><input id="db_pass" name="db_pass" type="password" value="">

        <h2>Poczta (opcjonalnie)</h2>
        <p class="hint">Bez skrzynki gra działa, ale nie wyśle maili (kody potwierdzenia, przypomnienia). Możesz ją dopisać później w <code>.env</code>.</p>
        <div class="row">
            <div><label for="mail_host">Serwer SMTP</label><input id="mail_host" name="mail_host" value="<?= h($form['mail_host']) ?>" placeholder="np. s78.cyber-folks.pl"></div>
            <div><label for="mail_port">Port</label><input id="mail_port" name="mail_port" inputmode="numeric" value="<?= h($form['mail_port']) ?>"></div>
        </div>
        <label for="mail_user">Adres skrzynki</label><input id="mail_user" name="mail_user" type="email" value="<?= h($form['mail_user']) ?>" placeholder="typer@typer-klubu.pl">
        <label for="mail_pass">Hasło skrzynki</label><input id="mail_pass" name="mail_pass" type="password" value="">

        <button type="submit">Zapisz i instaluj</button>
    </form>
<?php } elseif ($state === 'wait') { ?>
    <div class="card">
        <p><strong>Plik .env jest zapisany.</strong> Serwer tworzy teraz tabele i dane startowe (zadanie cron co minutę). Strona odświeży się sama.</p>
        <p class="hint">Jeśli to trwa dłużej niż 3 minuty, sprawdź, czy w panelu hostingu jest cron z <code>narzedzia/instaluj-na-serwerze.sh</code>, i zajrzyj do <code>storage/logs/instalacja.log</code>.</p>
    </div>
<?php } else { ?>
    <div class="ok">Instalacja serwera zakończona.</div>
    <a class="btn" href="/instalacja">Krok 2: klub, nazwa gry i konto administratora</a>
<?php } ?>
</main>
</body>
</html>
