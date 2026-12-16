<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

Session::role_include('admin');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/admin/kampus', 303);
}

function assert_unique_name(string $name, int $ignoreId = 0): void
{
    $exists = DB::fetch(DB::query(
        'SELECT 1 FROM campuses WHERE LOWER(campus_name) = LOWER(?) AND campus_id <> ? LIMIT 1',
        [$name, $ignoreId]
    ));

    if ($exists) {
        throw new InvalidArgumentException('Nama kampus sudah ada.');
    }
}

function create(): void
{
    $validation = Validator::make(['nama' => 'bail|required|string|max:255'], $_POST);

    if ($validation->isFailed())
        throw new InvalidArgumentException(implode(' ', parse_errors($validation)));

    $result = $validation->validated();

    $name = trim((string) $result['nama']);

    if ($name === '') {
        throw new InvalidArgumentException('Nama kampus wajib diisi.');
    }

    assert_unique_name($name);

    DB::query('INSERT INTO campuses (campus_name) VALUES (?)', [$name]);
}

function update(): void
{
    $validation = Validator::make([
        'id' => 'bail|required|numeric|min:1',
        'nama' => 'bail|required|string|max:255'
    ], $_POST);

    if ($validation->isFailed())
        throw new InvalidArgumentException(implode(' ', parse_errors($validation)));

    $result = $validation->validated();

    $name = trim((string) $result['nama']);
    $id = (int) $result['id'];

    if ($name === '') {
        throw new InvalidArgumentException('Nama kampus wajib diisi.');
    }

    $current = DB::fetch(DB::query('SELECT campus_name FROM campuses WHERE campus_id = ?', [$id]));

    if (!is_array($current)) {
        throw new InvalidArgumentException('Kampus tidak ditemukan.');
    }

    assert_unique_name($name, $id);

    $oldName = (string) $current['campus_name'];

    DB::connection()->beginTransaction();

    try {
        DB::query('UPDATE campuses SET campus_name = ?, updated_at = CURRENT_TIMESTAMP WHERE campus_id = ?', [$name, $id]);

        if ($oldName !== $name) {
            DB::query('UPDATE user_profiles SET campus = ?, updated_at = CURRENT_TIMESTAMP WHERE campus = ?', [$name, $oldName]);
        }

        DB::connection()->commit();
    } catch (Throwable $error) {
        if (DB::connection()->inTransaction()) {
            DB::connection()->rollBack();
        }
        throw $error;
    }
}

function delete(): void
{
    $id = (int) ($_POST['id'] ?? 0);

    $campus = DB::fetch(DB::query('SELECT campus_name FROM campuses WHERE campus_id = ?', [$id]));

    if (!is_array($campus)) {
        throw new InvalidArgumentException('Kampus tidak ditemukan.');
    }

    if ((int) DB::fetch(DB::query('SELECT COUNT(*) AS total FROM user_profiles WHERE campus = ?', [$campus['campus_name']]))['total'] > 0) {
        throw new InvalidArgumentException('Kampus tidak dapat dihapus karena masih digunakan oleh pengguna.');
    }

    DB::query('DELETE FROM campuses WHERE campus_id = ?', [$id]);
}

function handle(): void
{
    $target = $_POST['target'] ?? '';

    try {
        if ($target === 'create') {
            create();
            flash('success', 'Kampus berhasil ditambahkan.');
        } elseif ($target === 'update') {
            update();
            flash('success', 'Kampus berhasil diperbarui.');
        } elseif ($target === 'delete') {
            delete();
            flash('success', 'Kampus berhasil dihapus.');
        } else {
            flash('error', 'Tindakan kampus tidak valid.');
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

    redirect('/admin/kampus', 303);
}

handle();
