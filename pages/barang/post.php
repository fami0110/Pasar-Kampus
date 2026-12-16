<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/barang', 303);
}

$session = Session::is_auth('/login');
$userId = (int) ($session['user_id'] ?? 0);

function upload_path(string $filePath): ?string
{
    $prefix = rtrim(BASEURL, '/') . '/public/uploads/';
    if (str_starts_with($filePath, $prefix)) {
        return substr($filePath, strlen($prefix));
    }
    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $filePath) === 1 || str_starts_with($filePath, '//')) {
        return null;
    }
    $relative = ltrim($filePath, '/');

    return $relative === '' ? null : $relative;
}

function hapus(): string
{
    global $userId;

    $data = ['id' => trim((string) ($_POST['id'] ?? ''))];

    $validation = Validator::make(['id' => 'bail|required|numeric'], $data);
    if ($validation->isFailed()) {
        throw new InvalidArgumentException(implode(' ', parse_errors($validation)));
    }

    $productId = (int) $data['id'];
    if ($productId < 1 || !DB::fetch(DB::query('SELECT product_id FROM products WHERE product_id = ? AND user_id = ?', [$productId, $userId]))) {
        throw new InvalidArgumentException('Barang tidak ditemukan.');
    }

    if (DB::fetch(DB::query(
        'SELECT pu.purchase_id
         FROM purchase pu
         LEFT JOIN invoice i ON i.purchase_id = pu.purchase_id
         WHERE pu.product_id = ? AND pu.cancelled_at IS NULL AND i.invoice_id IS NULL',
        [$productId]
    ))) {
        throw new InvalidArgumentException('Barang sedang dalam transaksi aktif, tidak dapat dihapus.');
    }

    $attachments = DB::fetchAll(DB::query('SELECT file_path FROM attachments WHERE product_id = ?', [$productId]));

    DB::connection()->beginTransaction();
    try {
        // attachments.product_id is ON DELETE SET NULL, so remove the rows explicitly.
        DB::query('DELETE FROM attachments WHERE product_id = ?', [$productId]);
        DB::query('DELETE FROM products WHERE product_id = ? AND user_id = ?', [$productId, $userId]);
        DB::connection()->commit();
    } catch (Throwable $error) {
        if (DB::connection()->inTransaction()) {
            DB::connection()->rollBack();
        }
        throw $error;
    }

    foreach ($attachments as $attachment) {
        $relative = upload_path((string) $attachment['file_path']);
        if ($relative !== null && Storage::check($relative)) {
            Storage::delete($relative);
        }
    }

    return 'Barang berhasil dihapus.';
}

function handle(): void
{
    try {
        if (($_POST['target'] ?? '') !== 'hapus') {
            throw new InvalidArgumentException('Tindakan barang tidak valid.');
        }

        flash('success', hapus());
        redirect('/barang', 303);
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    } catch (PDOException $error) {
        error_log($error->getMessage());
        flash('error', db_message($error));
    } catch (Throwable $error) {
        error_log($error->getMessage());
        flash('error', 'Terjadi kesalahan server.');
    }

    redirect('/barang', 303);
}

handle();
