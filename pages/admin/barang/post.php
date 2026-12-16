<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

Session::role_include('admin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/admin/barang', 303);
}

function delete(): void
{
    $validation = Validator::make(['id' => 'bail|required|numeric|min:1'], $_POST);
    if ($validation->isFailed()) {
        throw new InvalidArgumentException(implode(' ', parse_errors($validation)));
    }

    $id = (int) ((object) $validation->validated())->id;
    if (!DB::fetch(DB::query('SELECT product_id FROM products WHERE product_id = ?', [$id]))) {
        throw new InvalidArgumentException('Barang tidak ditemukan.');
    }

    DB::query("UPDATE products SET status = 'Dihapus', updated_at = CURRENT_TIMESTAMP WHERE product_id = ?", [$id]);
}

function handle(): void
{
    $target = $_POST['target'] ?? '';

    try {
        if ($target === 'delete') {
            delete();
            flash('success', 'Barang berhasil dihapus dari katalog.');
        } else {
            flash('error', 'Tindakan barang tidak valid.');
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

    redirect('/admin/barang', 303);
}

handle();
