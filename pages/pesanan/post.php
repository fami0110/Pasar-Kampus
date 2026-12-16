<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/pesanan', 303);
}

$session = Session::is_auth('/login');
$userId = (int) ($session['user_id'] ?? 0);

/** The purchase row, once the actor is proven to be one of its two parties. */
function purchase_for_actor(int $purchaseId, int $actorId): array
{
    $purchase = DB::fetch(DB::query(
        'SELECT * FROM v_purchase_history WHERE purchase_id = ?',
        [$purchaseId]
    ));

    if (!is_array($purchase)) {
        throw new InvalidArgumentException('Transaksi tidak ditemukan.');
    }
    if ((int) $purchase['seller_id'] !== $actorId && (int) $purchase['buyer_id'] !== $actorId) {
        throw new InvalidArgumentException('Kamu bukan pihak pada transaksi ini.');
    }

    return $purchase;
}

function save_meeting(): void
{
    global $userId;

    // `required` rejects the string "0", which is a valid coordinate.
    $input = [
        'purchase_id' => $_POST['purchase_id'] ?? '',
        'meeting_lat' => $_POST['meeting_lat'] ?? '',
        'meeting_lng' => $_POST['meeting_lng'] ?? '',
    ];
    foreach ($input as $value) {
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Tandai lokasi pada peta terlebih dahulu.');
        }
    }

    $validation = Validator::make([
        'purchase_id' => 'bail|required|numeric',
        'meeting_lat' => 'bail|numeric|min:-90|max:90',
        'meeting_lng' => 'bail|numeric|min:-180|max:180',
    ], $input);

    if ($validation->isFailed()) {
        throw new InvalidArgumentException('Tandai lokasi pada peta terlebih dahulu.');
    }

    $result = (object) $validation->validated();
    $purchaseId = (int) $result->purchase_id;
    purchase_for_actor($purchaseId, $userId);

    DB::query('SELECT set_meeting_point(?, ?, ?, ?)', [
        $purchaseId,
        $userId,
        (float) $result->meeting_lat,
        (float) $result->meeting_lng,
    ]);
}

function complete_order(): void
{
    global $userId;

    $validation = Validator::make(['purchase_id' => 'bail|required|numeric|min:1'], $_POST);

    if ($validation->isFailed()) {
        throw new InvalidArgumentException('Transaksi tidak valid.');
    }

    $purchaseId = (int) ((object) $validation->validated())->purchase_id;
    purchase_for_actor($purchaseId, $userId);

    DB::query('SELECT complete_purchase(?, ?)', [$purchaseId, $userId]);
}

function cancel_transaction(): void
{
    global $userId;

    $validation = Validator::make([
        'purchase_id' => 'bail|required|numeric',
        'reason' => 'bail|required|string|max:255',
    ], $_POST);

    if ($validation->isFailed()) {
        throw new InvalidArgumentException('Alasan pembatalan wajib diisi.');
    }

    $result = (object) $validation->validated();
    $purchaseId = (int) $result->purchase_id;
    purchase_for_actor($purchaseId, $userId);

    DB::query('SELECT cancel_purchase(?, ?, ?)', [
        $purchaseId,
        $userId,
        trim((string) $result->reason),
    ]);
}

function handle(): void
{
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $purchaseId = (int) ($_POST['purchase_id'] ?? 0);
    $fallback = $purchaseId > 0 ? '/pesanan/detail?id=' . $purchaseId : '/pesanan';

    try {
        switch ($action) {
            case 'meeting':
                save_meeting();
                flash('success', 'Titik temu berhasil ditetapkan.');
                break;

            case 'complete':
                complete_order();
                flash('success', 'Pesanan berhasil diselesaikan.');
                break;

            case 'cancel':
                cancel_transaction();
                flash('success', 'Transaksi dibatalkan.');
                break;

            default:
                throw new InvalidArgumentException('Tindakan tidak valid.');
        }
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    } catch (PDOException $error) {
        error_log($error->getMessage());
        flash('error', db_message($error));
    } catch (Throwable $error) {
        error_log($error->getMessage());
        flash('error', 'Terjadi kesalahan server.');
    }

    $target = redirect_target($_POST['redirect'] ?? '');
    redirect($target !== '' ? $target : $fallback, 303);
}

handle();
