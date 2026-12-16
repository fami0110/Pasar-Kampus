<?php

declare(strict_types=1);

use Azolee\Validator\Contracts\CustomRule;
use Azolee\Validator\Validator;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    redirect('/my', 303);
}

$session = Session::is_auth('/login');
$userId = (int) ($session['user_id'] ?? 0);

if (($session['role'] ?? '') === 'admin') {
    redirect('/admin', 303);
}

$existing = DB::fetch(DB::query(
    'SELECT profile_id FROM user_profiles WHERE user_id = ? ORDER BY profile_id DESC LIMIT 1',
    [$userId]
));
if ($existing) {
    redirect('/', 303);
}

const KOTA_MALANG_KECAMATAN = ['Blimbing', 'Klojen', 'Kedungkandang', 'Sukun', 'Lowokwaru'];

/**
 * The library's max rule compares numeric strings as numbers, which rejects any
 * digit-only value longer than the limit itself (phone numbers, NIMs).
 */
final class MaxLength implements CustomRule
{
    public function __construct(private int $length, private string $label)
    {
    }

    public function validate(mixed $value, string $key, mixed $dataToValidate): bool
    {
        return is_null($value) || (is_string($value) && mb_strlen($value) <= $this->length);
    }

    public function message(): string
    {
        return "{$this->label} maksimal {$this->length} karakter.";
    }
}

function save_profile(): string
{
    global $userId;

    $labels = [
        'name' => 'Nama',
        'phone' => 'Nomor telepon',
        'campus' => 'Kampus',
        'student_number' => 'NIM',
        'district' => 'Kecamatan',
        'subdistrict' => 'Kelurahan',
        'preferences' => 'Preferensi',
    ];

    $data = [];
    foreach (['name', 'phone', 'campus', 'student_number', 'district', 'subdistrict'] as $field) {
        $value = $_POST[$field] ?? null;
        $data[$field] = is_string($value) ? trim($value) : $value;
    }
    $data['preferences'] = $_POST['preferences'] ?? null;
    $data['location_lat'] = is_string($_POST['location_lat'] ?? null) ? trim($_POST['location_lat']) : '';
    $data['location_lng'] = is_string($_POST['location_lng'] ?? null) ? trim($_POST['location_lng']) : '';

    $validation = Validator::make([
        'name' => ['bail', 'required', 'string', 'min:2', new MaxLength(255, 'Nama')],
        'phone' => ['bail', 'required', 'string', 'regex:/^(\+62|62|0)8[1-9][0-9]{6,11}$/'],
        'campus' => ['bail', 'required', 'string', new MaxLength(255, 'Kampus')],
        'student_number' => ['bail', 'required', 'string', 'regex:/^[0-9]{6,20}$/'],
        'district' => ['bail', 'required', 'string', 'in:' . implode(',', KOTA_MALANG_KECAMATAN)],
        'subdistrict' => ['bail', 'required', 'string', new MaxLength(255, 'Kelurahan')],
        'preferences' => ['bail', 'required', 'array'],
    ], $data);

    if ($validation->isFailed()) {
        throw new InvalidArgumentException(implode(' ', parse_errors($validation, $labels)));
    }

    $result = $validation->validated();

    $campus = (string) ($result['campus'] ?? '');
    if (!DB::fetch(DB::query('SELECT 1 FROM campuses WHERE campus_name = ? LIMIT 1', [$campus]))) {
        throw new InvalidArgumentException('Pilih kampus dari daftar.');
    }

    $preferences = array_values(array_unique(array_filter(
        (array) ($result['preferences'] ?? []),
        static fn ($id): bool => is_string($id) && ctype_digit($id) && (int) $id > 0
    )));
    if ($preferences === []) {
        throw new InvalidArgumentException('Pilih minimal satu kategori.');
    }
    $placeholders = implode(',', array_fill(0, count($preferences), '?'));
    $validCount = (int) DB::fetch(DB::query(
        "SELECT COUNT(*) AS total FROM categories WHERE categories_id IN ({$placeholders})",
        $preferences
    ))['total'];
    if ($validCount !== count($preferences)) {
        throw new InvalidArgumentException('Preferensi kategori tidak valid.');
    }

    $lat = $data['location_lat'];
    $lng = $data['location_lng'];
    if (($lat === '') !== ($lng === '')) {
        throw new InvalidArgumentException('Lokasi tidak lengkap.');
    }
    if ($lat !== '' && (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180)) {
        throw new InvalidArgumentException('Lokasi tidak valid.');
    }

    $conflict = DB::fetch(DB::query(
        'SELECT profile_identity_conflict(0, ?, ?) AS conflict',
        [(string) ($result['phone'] ?? ''), (string) ($result['student_number'] ?? '')]
    ))['conflict'];

    if ($conflict !== null) {
        throw new InvalidArgumentException($conflict);
    }

    DB::connection()->beginTransaction();
    try {
        $row = DB::fetch(DB::query(
            'INSERT INTO user_profiles (user_id, name, phone, campus, student_number, district, subdistrict, default_lat, default_lng)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING profile_id',
            [
                $userId,
                (string) ($result['name'] ?? ''),
                (string) ($result['phone'] ?? ''),
                $campus,
                (string) ($result['student_number'] ?? ''),
                (string) ($result['district'] ?? ''),
                (string) ($result['subdistrict'] ?? ''),
                $lat === '' ? null : (float) $lat,
                $lng === '' ? null : (float) $lng,
            ]
        ));
        $profileId = (int) $row['profile_id'];

        foreach ($preferences as $categoryId) {
            DB::query('INSERT INTO user_preferences (profile_id, category_id) VALUES (?, ?)', [$profileId, (int) $categoryId]);
        }
        DB::connection()->commit();
    } catch (Throwable $error) {
        if (DB::connection()->inTransaction()) {
            DB::connection()->rollBack();
        }
        throw $error;
    }

    $_SESSION['name'] = (string) ($result['name'] ?? '');

    return 'Profil berhasil disimpan.';
}

function handle(): void
{
    try {
        $message = save_profile();
    } catch (InvalidArgumentException $error) {
        flash('error', $error->getMessage());
        redirect('/my', 303);
    } catch (PDOException $error) {
        error_log($error->getMessage());
        flash('error', db_message($error));
        redirect('/my', 303);
    } catch (Throwable $error) {
        error_log($error->getMessage());
        flash('error', 'Terjadi kesalahan server.');
        redirect('/my', 303);
    }

    flash('success', $message);
    redirect('/', 303);
}

handle();
