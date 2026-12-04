<?php
/**
 * Serverer et regnskabsbilag fra uploads/bilag/ — kun til bestyrelsen.
 * uploads/ er spærret for direkte adgang via .htaccess.
 *
 * ?id=12            viser filen i browseren (PDF og billeder)
 * ?id=12&download=1 gemmer filen med sit oprindelige navn
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/regnskab.php';

if (!regnskab_kan_se(auth_user())) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Kun for bestyrelsen.');
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$stmt = $pdo->prepare('SELECT file_name, original_name, mime_type FROM regnskab_bilag WHERE id = :id LIMIT 1');
$stmt->execute([':id' => (int)$id]);
$bilag = $stmt->fetch();

// basename(): et manipuleret filnavn i databasen kan ikke pege uden for mappen.
$sti = $bilag ? regnskab_bilag_dir() . '/' . basename((string)$bilag['file_name']) : '';

if (!$bilag || !is_file($sti)) {
    http_response_code(404);
    exit;
}

$mime = isset(REGNSKAB_BILAG_TYPER[$bilag['mime_type']]) ? $bilag['mime_type'] : 'application/octet-stream';

// PDF og almindelige billeder må vises i browseren; HEIC kan browsere ikke
// vise, så den hentes ned.
$inline = in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
    && filter_input(INPUT_GET, 'download', FILTER_VALIDATE_INT) !== 1;
$navn = str_replace(['"', "\r", "\n"], '', basename((string)$bilag['original_name'])) ?: basename($sti);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($sti));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $navn . '"');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');

readfile($sti);
