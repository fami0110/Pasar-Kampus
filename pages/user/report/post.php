<?php

declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'submit-report') {
    $isJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || ($_POST['ajax'] ?? '') === '1';
    $rawProductId = (int) ($_POST['product_id'] ?? 1);

    $fail = static function (string $message, int $status) use ($isJson, $rawProductId): never {
        if ($isJson) {
            response_json(['success' => false, 'error' => $message], $status);
        }
        flash('error', $message);
        redirect('/barang?id=' . $rawProductId, 303);
    };

    try {
        $session = Session::get();
        $userId = $session['user_id'] ?? null;
        if ($userId === null) {
            $guestUser = DB::fetch(DB::query("SELECT user_id FROM users WHERE role = 'user' ORDER BY user_id ASC LIMIT 1"));
            $userId = $guestUser['user_id'] ?? 2;
        }

        $productRow = DB::fetch(DB::query("SELECT product_id FROM products WHERE product_id = ?", [$rawProductId]));
        $validProductId = $productRow ? (int)$productRow['product_id'] : (int)(DB::fetch(DB::query("SELECT product_id FROM products ORDER BY product_id ASC LIMIT 1"))['product_id'] ?? 1);

        $jenis = trim((string)($_POST['jenis'] ?? 'Barang'));
        $kategori = trim((string)($_POST['kategori'] ?? 'Lainnya'));
        $deskripsi = trim((string)($_POST['deskripsi'] ?? ''));

        if ($kategori === '') {
            $kategori = 'Lainnya';
        }

        $reportType = $kategori;
        if ($jenis === 'Pengguna') {
            $reportType = 'Pengguna: ' . $kategori;
        }

        $stmt = DB::query(
            "INSERT INTO report_users (user_id, product_id, report_type, description, review_status, decision, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'Menunggu', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
             RETURNING report_id",
            [$userId, $validProductId, $reportType, $deskripsi]
        );
        $newReport = DB::fetch($stmt);
        $reportId = (int)($newReport['report_id'] ?? 0);

        // Process file attachments if provided
        if ($reportId > 0 && isset($_FILES['lampiran'])) {
            $files = $_FILES['lampiran'];
            $uploadTarget = 'report_users';

            $names = is_array($files['name']) ? $files['name'] : [$files['name']];
            $tmpNames = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
            $errors = is_array($files['error']) ? $files['error'] : [$files['error']];

            foreach ($names as $idx => $origName) {
                if (($errors[$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }

                $ext = pathinfo((string)$origName, PATHINFO_EXTENSION);
                $cleanName = 'report_' . $reportId . '_' . bin2hex(random_bytes(6)) . ($ext ? '.' . strtolower($ext) : '.jpg');

                if (!Storage::store($uploadTarget, ['error' => $errors[$idx], 'tmp_name' => $tmpNames[$idx]], $cleanName)) {
                    continue;
                }

                $storedPath = $uploadTarget . '/' . $cleanName;
                DB::query(
                    "INSERT INTO attachments (report_id, product_id, attachment_type, file_path, file_name, created_at, updated_at)
                     VALUES (?, ?, 1, ?, ?, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)",
                    [$reportId, $validProductId, $storedPath, (string)$origName]
                );
            }
        }

        if ($isJson) {
            response_json([
                'success' => true,
                'message' => 'Aduan berhasil dikirim! Laporan Anda telah masuk ke dashboard admin untuk ditinjau.',
                'report_id' => $reportId
            ], 200);
        }

        flash('success', 'Aduan berhasil dikirim ke Admin untuk ditinjau.');
        redirect('/barang?id=' . $rawProductId, 303);
    } catch (InvalidArgumentException $error) {
        $fail($error->getMessage(), 400);
    } catch (PDOException $error) {
        error_log($error->getMessage());
        $fail(db_message($error), 500);
    } catch (Throwable $error) {
        error_log($error->getMessage());
        $fail('Terjadi kesalahan server.', 500);
    }
}
