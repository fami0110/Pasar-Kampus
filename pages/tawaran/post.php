<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/tawaran', 303);
}

$session = Session::is_auth('/login');
$userId = (int) ($session['user_id'] ?? 0);

function post_id(string $field, string $label): int
{
    $validation = Validator::make(
        [$field => 'bail|required|numeric'],
        [$field => $_POST[$field] ?? '']
    );

    if ($validation->isFailed()) {
        throw new InvalidArgumentException($label . ' tidak valid.');
    }

    $value = (int) ((object) $validation->validated())->{$field};
    if ($value < 1) {
        throw new InvalidArgumentException($label . ' tidak valid.');
    }

    return $value;
}

function handle(): void
{
    global $userId;

    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $fallbacks = [
        'nego' => '/tawaran',
        'beli' => '/tawaran',
    ];
    $fallback = $fallbacks[$action] ?? '/tawaran';

    try {
        switch ($action) {
            case 'nego':
                $productId = post_id('product_id', 'Barang');
                DB::query('SELECT place_offer(?, ?, ?)', [$productId, $userId, post_id('price', 'Harga tawaran')]);
                flash('success', 'Tawaran berhasil dikirim.');
                break;

            case 'beli':
                $productId = post_id('product_id', 'Barang');
                DB::query('SELECT create_purchase(?, ?)', [$productId, $userId]);
                flash('success', 'Pembelian berhasil diajukan.');
                break;

            default:
                throw new InvalidArgumentException('Tindakan tawaran tidak valid.');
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
