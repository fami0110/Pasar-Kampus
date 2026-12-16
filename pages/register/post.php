<?php

declare(strict_types=1);

use Azolee\Validator\Validator;

function register_target(): string
{
    return redirect_target($_POST['redirect'] ?? '');
}

$session = Session::get();
if (isset($session['user_id'])) {
    $target = register_target();
    redirect(($session['role'] ?? '') === 'admin' ? '/admin' : ($target !== '' ? $target : '/'), 302);
}

function process(): void
{
    $validation = Validator::make([
        'email' => 'bail|required|string|email|max:50',
        'password' => 'bail|required|string|min:8',
    ], $_POST);

    if ($validation->isFailed()) {
        flash('error', implode(' ', parse_errors($validation)));
        return;
    }
    
    $result = (object) $validation->validated();

    $existingUser = DB::query(
        'SELECT user_id FROM users WHERE email = :email',
        ["email" => $result->email],
        'fetch'
    );
    if ($existingUser) {
        flash('error', 'Email sudah terdaftar. Silakan masuk.');
        return;
    }

    DB::query(
        "INSERT INTO users (email, password, role) VALUES (:email, :password, 'user') RETURNING user_id",
        ["email" => $result->email, "password" => password_hash($result->password, PASSWORD_DEFAULT)],
        "fetch"
    );

    $target = register_target();
    flash('success', 'Akun berhasil dibuat! Silakan masuk.');
    redirect('/login' . ($target !== '' ? '?redirect=' . rawurlencode($target) : ''), 303);
}

function handle(): void
{
    $target = register_target();
    $failureUrl = '/register' . ($target !== '' ? '?redirect=' . rawurlencode($target) : '');

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        redirect($failureUrl, 303);
    }

    try {
        process();
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
    } catch (PDOException $error) {
        error_log($error->getMessage());
        flash('error', db_message($error));
    } catch (Throwable $error) {
        error_log($error->getMessage());
        flash('error', 'Terjadi kesalahan server.');
    }
    redirect($failureUrl, 303);
}

handle();
