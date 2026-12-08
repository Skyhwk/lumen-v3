<?php

namespace App\Http\Controllers\api;

use App\Models\MasterPelanggan;
use App\Models\GenerateLink;
use App\Models\MasterKaryawan;
use App\Services\SelfRegistration\SelfRegistrationMailer;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\customer\Users;

class RegistrasiCustomerController extends Controller
{
    const TOKEN_TTL_HOURS = 24;

    public function index(Request $request)
    {
        $data = Users::where('role_id', 2)
            ->orderBy('id', 'desc')
            ->get();

        $allPelangganIds = $data->pluck('id_pelanggan')
            ->filter()
            ->flatMap(function ($item) {
                return json_decode($item, true) ?? [];
            })
            ->unique()
            ->values();

        $pelanggan = MasterPelanggan::whereIn('id_pelanggan', $allPelangganIds)
            ->get()
            ->keyBy('id_pelanggan');

        $emails = $data->pluck('email')->filter()->map(function ($email) {
            return strtolower(trim((string) $email));
        })->unique()->values()->all();

        $userIds = $data->pluck('id')->all();

        $regs = collect();
        if (!empty($emails) || !empty($userIds)) {
            $regs = DB::table('self_registration_customer')
                ->where(function ($q) use ($emails, $userIds) {
                    if (!empty($emails)) {
                        $q->whereIn('email', $emails);
                    }
                    if (!empty($userIds)) {
                        $method = !empty($emails) ? 'orWhereIn' : 'whereIn';
                        $q->{$method}('user_id', $userIds);
                    }
                })
                ->orderByDesc('id')
                ->get();
        }

        $regByUser = [];
        $regByEmail = [];
        foreach ($regs as $reg) {
            if (!empty($reg->user_id) && !isset($regByUser[(int) $reg->user_id])) {
                $regByUser[(int) $reg->user_id] = $reg;
            }
            $emailKey = strtolower(trim((string) $reg->email));
            if ($emailKey !== '' && !isset($regByEmail[$emailKey])) {
                $regByEmail[$emailKey] = $reg;
            }
        }

        $data->transform(function ($item) use ($pelanggan, $regByUser, $regByEmail) {
            $ids = json_decode($item->id_pelanggan, true) ?? [];

            $item->pelanggan = collect($ids)
                ->map(fn ($id) => $pelanggan[$id] ?? null)
                ->filter()
                ->values();

            $emailKey = strtolower(trim((string) $item->email));
            $reg = $regByUser[(int) $item->id] ?? ($regByEmail[$emailKey] ?? null);

            $item->registration_id = $reg ? (int) $reg->id : null;
            $item->invite_status = $reg ? (string) $reg->status : null;
            $item->last_sent_at = $reg && $reg->last_sent_at ? (string) $reg->last_sent_at : null;
            $item->invite_expired_at = $reg && $reg->expired_at ? (string) $reg->expired_at : null;
            $item->can_send_invite = (int) $item->is_active !== 1
                && $reg
                && in_array($reg->status, ['pending', 'signed', 'expired'], true);
            $item->invite_sent = $reg && !empty($reg->last_sent_at);

            if ($reg && $reg->last_sent_at) {
                $item->emailed_at = $item->emailed_at ?: $reg->last_sent_at;
            }

            return $item;
        });

        return response()->json([
            'message' => 'Data customer berhasil ditampilkan',
            'data' => $data,
            'status' => 200,
            'success' => true
        ], 200);
    }

    public function getCustomer(Request $request)
    {
        try {
            $search = trim($request->search ?? '');
            $userId = (int) ($request->user_id ?? 0);

            if ($search === '') {
                return response()->json([
                    'message' => 'Customer data displayed successfully',
                    'data' => [],
                    'status' => 200,
                    'success' => true
                ], 200);
            }

            $occupied = array_keys($this->occupiedCustomerCodes($userId));

            $query = MasterPelanggan::query()
                ->where('is_active', true)
                ->when($occupied, function ($q) use ($occupied) {
                    $q->whereNotIn('id_pelanggan', $occupied);
                })
                ->select('id_pelanggan', 'nama_pelanggan');

            $query->where(function ($q) use ($search) {
                $q->where('nama_pelanggan', 'like', '%' . $search . '%')
                    ->orWhere('id_pelanggan', 'like', '%' . $search . '%');
            });

            $data = $query
                ->orderBy('nama_pelanggan', 'asc')
                ->limit(50)
                ->get();

            return response()->json([
                'message' => 'Customer data displayed successfully',
                'data' => $data,
                'status' => 200,
                'success' => true
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'data' => [],
                'status' => 500,
                'success' => false
            ], 500);
        }
    }

    public function store(Request $request)
    {
        $email = strtolower(trim((string) $request->email));
        $nama = trim((string) ($request->nama_lengkap ?? ''));
        $ids = $request->input('id_pelanggan', []);
        if (!is_array($ids)) {
            $decoded = json_decode((string) $ids, true);
            $ids = is_array($decoded) ? $decoded : [];
        }
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        $requestId = (int) ($request->id ?? 0);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'Format email tidak valid',
                'status' => 422,
                'success' => false,
            ], 422);
        }

        if ($nama === '' || $ids === []) {
            return response()->json([
                'message' => 'Nama PIC dan pelanggan wajib diisi',
                'status' => 422,
                'success' => false,
            ], 422);
        }

        $portal = DB::connection('portal_customer');
        $portal->beginTransaction();
        DB::beginTransaction();

        try {
            $existingUser = Users::where('email', $email)
                ->when($requestId > 0, function ($q) use ($requestId) {
                    $q->where('id', '!=', $requestId);
                })
                ->lockForUpdate()
                ->first();

            if ($existingUser && (int) $existingUser->is_active === 1) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Email sudah terdaftar',
                    'status' => 400,
                    'success' => false,
                ], 400);
            }

            if ($existingUser && (int) $existingUser->is_active !== 1 && $requestId < 1) {
                $requestId = (int) $existingUser->id;
            }

            $dupReg = DB::table('self_registration_customer')
                ->where('email', $email)
                ->whereIn('status', ['pending', 'signed'])
                ->lockForUpdate()
                ->first();

            if ($dupReg) {
                $regUserId = (int) ($dupReg->user_id ?? 0);
                if ($regUserId > 0 && $regUserId !== $requestId) {
                    $portal->rollBack();
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Email sudah terdaftar',
                        'status' => 400,
                        'success' => false,
                    ], 400);
                }
            }

            $occupied = $this->occupiedCustomerCodes($requestId);
            foreach ($ids as $code) {
                if (isset($occupied[$code])) {
                    $portal->rollBack();
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Pelanggan ' . $code . ' sudah terikat akun lain',
                        'status' => 400,
                        'success' => false,
                    ], 400);
                }
            }

            $now = Carbon::now();
            $jsonIds = json_encode($ids);

            if ($requestId > 0) {
                $user = Users::where('id', $requestId)->lockForUpdate()->first();
                if (!$user) {
                    $portal->rollBack();
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Data customer tidak ditemukan',
                        'status' => 404,
                        'success' => false,
                    ], 404);
                }

                if ((int) $user->is_active === 1) {
                    $user->nama_lengkap = $nama;
                    $user->email = $email;
                    $user->id_pelanggan = $jsonIds;
                    $user->updated_by = $this->karyawan;
                    $user->updated_at = $now;
                    $user->save();

                    $portal->commit();
                    DB::commit();

                    return response()->json([
                        'message' => 'Data customer berhasil disimpan',
                        'status' => 200,
                        'success' => true,
                    ], 200);
                }

                $user->nama_lengkap = $nama;
                $user->email = $email;
                $user->id_pelanggan = $jsonIds;
                $user->updated_by = $this->karyawan;
                $user->updated_at = $now;
                $user->is_active = 0;
                $user->save();
            } else {
                $emailName = explode('@', $email)[0];
                $username = $this->uniqueUsername($emailName, $email);

                $user = new Users();
                $user->nama_lengkap = $nama;
                $user->username = $username;
                $user->email = $email;
                $user->password = Hash::make(bin2hex(random_bytes(16)));
                $user->id_pelanggan = $jsonIds;
                $user->created_by = $this->karyawan;
                $user->created_at = $now;
                $user->updated_at = $now;
                $user->role_id = 2;
                $user->is_active = 0;
                $user->is_completed_boarding = 0;
                $user->save();
            }

            $this->upsertInviteRecord((int) $user->id, $email, $ids, $now);

            $emailOwners = Users::where('email', $email)->lockForUpdate()->get(['id', 'is_active']);
            if ($emailOwners->where('is_active', 1)->count() > 0 && (int) $user->is_active !== 1) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Email sudah terdaftar',
                    'status' => 400,
                    'success' => false,
                ], 400);
            }
            if ($emailOwners->count() > 1) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Email sudah terdaftar',
                    'status' => 400,
                    'success' => false,
                ], 400);
            }

            $portal->commit();
            DB::commit();

            return response()->json([
                'message' => 'Undangan pelanggan tersimpan. Kirim link agar pelanggan menandatangani surat dan membuat password.',
                'data' => [
                    'id' => (int) $user->id,
                    'email' => $email,
                    'is_active' => 0,
                ],
                'status' => 200,
                'success' => true,
            ], 200);
        } catch (\Exception $ex) {
            $portal->rollBack();
            DB::rollBack();
            Log::error('registrasi_customer_store_failed', [
                'message' => $ex->getMessage(),
                'email' => $email,
            ]);
            return response()->json([
                'message' => $ex->getMessage(),
                'line' => $ex->getLine(),
                'status' => 500,
                'success' => false,
            ], 500);
        }
    }

    public function sendLink(Request $request)
    {
        $userId = (int) ($request->id ?? 0);
        if ($userId < 1) {
            return response()->json([
                'message' => 'ID tidak valid',
                'status' => 422,
                'success' => false,
            ], 422);
        }

        $portal = DB::connection('portal_customer');
        $portal->beginTransaction();
        DB::beginTransaction();

        try {
            $user = Users::where('id', $userId)->lockForUpdate()->first();
            if (!$user) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Data customer tidak ditemukan',
                    'status' => 404,
                    'success' => false,
                ], 404);
            }

            if ((int) $user->is_active === 1) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Email sudah terdaftar',
                    'status' => 400,
                    'success' => false,
                ], 400);
            }

            $email = strtolower(trim((string) $user->email));
            $ids = json_decode((string) $user->id_pelanggan, true);
            if (!is_array($ids) || count($ids) === 0) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Pelanggan belum dipilih',
                    'status' => 422,
                    'success' => false,
                ], 422);
            }
            $ids = array_values(array_filter(array_map('strval', $ids)));

            $reg = DB::table('self_registration_customer')
                ->where(function ($q) use ($user, $email) {
                    $q->where('user_id', $user->id)
                        ->orWhere('email', $email);
                })
                ->whereIn('status', ['pending', 'signed', 'expired'])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $now = Carbon::now();
            if (!$reg) {
                $regId = $this->upsertInviteRecord((int) $user->id, $email, $ids, $now);
                $reg = DB::table('self_registration_customer')->where('id', $regId)->lockForUpdate()->first();
            }

            if (!$reg) {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Undangan tidak ditemukan',
                    'status' => 404,
                    'success' => false,
                ], 404);
            }

            if ($reg->status === 'used') {
                $portal->rollBack();
                DB::rollBack();
                return response()->json([
                    'message' => 'Email sudah terdaftar',
                    'status' => 400,
                    'success' => false,
                ], 400);
            }

            DB::table('self_registration_customer')
                ->where('email', $email)
                ->where('id', '!=', $reg->id)
                ->whereIn('status', ['pending', 'expired'])
                ->update([
                    'status' => 'revoked',
                    'updated_at' => $now,
                ]);

            $raw = bin2hex(random_bytes(32));
            $hash = hash('sha256', $raw);
            $link = $this->buildInviteLink($raw);
            $expiredAt = $now->copy()->addHours(self::TOKEN_TTL_HOURS);
            $keepStatus = $reg->status === 'signed' ? 'signed' : 'pending';

            DB::table('self_registration_customer')
                ->where('id', $reg->id)
                ->update([
                    'email' => $email,
                    'user_id' => $user->id,
                    'is_self_registration' => false,
                    'token' => $hash,
                    'link' => $link,
                    'id_pelanggan' => json_encode($ids),
                    'status' => $keepStatus,
                    'expired_at' => $expiredAt,
                    'last_sent_at' => $now,
                    'updated_at' => $now,
                    'fail_reason' => null,
                ]);

            $user->is_emailed = true;
            $user->emailed_at = $now->format('Y-m-d H:i:s');
            $user->emailed_by = $this->karyawan;
            $user->save();

            $portal->commit();
            DB::commit();

            $sent = false;
            try {
                $sent = (bool) (new SelfRegistrationMailer())->send(
                    $email,
                    (string) ($user->nama_lengkap ?: ''),
                    $link
                );
            } catch (\Throwable $mailEx) {
                Log::error('registrasi_customer_invite_mail_failed', [
                    'email' => $email,
                    'message' => $mailEx->getMessage(),
                ]);
                $sent = false;
            }

            if (!$sent) {
                return response()->json([
                    'message' => 'Email gagal dikirim. Silakan coba lagi.',
                    'data' => [
                        'id' => (int) $user->id,
                        'registration_id' => (int) $reg->id,
                        'can_retry' => true,
                    ],
                    'status' => 400,
                    'success' => false,
                ], 400);
            }

            return response()->json([
                'message' => empty($reg->last_sent_at)
                    ? 'Link undangan berhasil dikirim'
                    : 'Link undangan berhasil dikirim ulang',
                'data' => [
                    'id' => (int) $user->id,
                    'registration_id' => (int) $reg->id,
                    'expired_at' => $expiredAt->toDateTimeString(),
                ],
                'status' => 200,
                'success' => true,
            ], 200);
        } catch (\Exception $ex) {
            $portal->rollBack();
            DB::rollBack();
            Log::error('registrasi_customer_send_link_failed', [
                'message' => $ex->getMessage(),
                'id' => $userId,
            ]);
            return response()->json([
                'message' => $ex->getMessage(),
                'status' => 500,
                'success' => false,
            ], 500);
        }
    }

    public function handleGenerateLink(Request $request)
    {
        return $this->sendLink($request);
    }

    public function handleDeleteUser(Request $request)
    {
        DB::connection('portal_customer')->beginTransaction();
        DB::beginTransaction();
        try {
            $user = Users::where('id', $request->id)->lockForUpdate()->first();

            if ($user != null) {
                $user->is_active = false;
                $user->save();

                DB::table('self_registration_customer')
                    ->where('user_id', $user->id)
                    ->whereIn('status', ['pending', 'expired'])
                    ->update([
                        'status' => 'revoked',
                        'updated_at' => Carbon::now(),
                    ]);
            }

            DB::connection('portal_customer')->commit();
            DB::commit();
            return response()->json([
                'message' => 'Data customer berhasil dihapus',
                'status' => 200,
                'success' => true
            ], 200);
        } catch (\Exception $e) {
            DB::connection('portal_customer')->rollBack();
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage(),
                'status' => 500,
                'line' => $e->getLine()
            ], 500);
        }
    }

    public function sendEmail(Request $request)
    {
        return $this->sendLink($request);
    }

    public function getLink(Request $request)
    {
        try {
            $userId = (int) ($request->id ?? 0);
            $reg = DB::table('self_registration_customer')
                ->where('user_id', $userId)
                ->whereIn('status', ['pending', 'signed'])
                ->orderByDesc('id')
                ->first();

            if (!$reg || empty($reg->link)) {
                return response()->json(['message' => 'Link not found'], 404);
            }

            return response()->json(['link' => $reg->link], 200);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function encrypt($data)
    {
        $ENCRYPTION_KEY = 'intilab_jaya';
        $ENCRYPTION_ALGORITHM = 'AES-256-CBC';
        $EncryptionKey = base64_decode($ENCRYPTION_KEY);
        $InitializationVector = openssl_random_pseudo_bytes(openssl_cipher_iv_length($ENCRYPTION_ALGORITHM));
        $EncryptedText = openssl_encrypt($data, $ENCRYPTION_ALGORITHM, $EncryptionKey, 0, $InitializationVector);
        return base64_encode($EncryptedText . '::' . $InitializationVector);
    }

    public function decrypt($data = null)
    {
        $ENCRYPTION_KEY = 'intilab_jaya';
        $ENCRYPTION_ALGORITHM = 'AES-256-CBC';
        $EncryptionKey = base64_decode($ENCRYPTION_KEY);
        list($Encrypted_Data, $InitializationVector) = array_pad(explode('::', base64_decode($data), 2), 2, null);
        $data = openssl_decrypt($Encrypted_Data, $ENCRYPTION_ALGORITHM, $EncryptionKey, 0, $InitializationVector);
        return explode("|", $data);
    }

    public function cheklink(Request $request)
    {
        try {
            $generateLink = GenerateLink::where('token', $request->token)
                ->where('key', $request->key)->first();

            if (!$generateLink) {
                return response()->json([
                    'message' => 'Link not found',
                    'status' => 404,
                    'success' => false
                ], 404);
            }

            if (DATE('Y-m-d') > $generateLink->expired) {
                $link_lama = GenerateLink::where('token', $request->token)->first();

                DB::table('expired_link_quotation')
                    ->insert([
                        "token" => $link_lama->token,
                        "key" => $link_lama->key,
                        "id_quotation" => $link_lama->id_quotation,
                        "quotation_status" => $link_lama->quotation_status,
                        "expired" => $link_lama->expired,
                        "password" => $link_lama->password,
                        "fileName" => $link_lama->fileName,
                        "fileName_pdf" => $link_lama->fileName_pdf,
                        "type" => $link_lama->type,
                        "created_at" => $link_lama->created_at,
                        "created_by" => $link_lama->created_by,
                        "status" => $link_lama->status,
                        "is_reschedule" => $link_lama->is_reschedule
                    ]);

                $link_lama->delete();
                return response()
                    ->json(['message' => 'link has expired', 'status' => '300'], 300);
            }

            $header = Users::where('id', $generateLink->id_quotation)->first();
            $pelangganId = json_decode($header->id_pelanggan);
            $tempPerushaan = [];
            $namaPelanggan = MasterPelanggan::select('id_pelanggan', 'nama_pelanggan')->whereIn('id_pelanggan', $pelangganId)->get();
            $pic = MasterKaryawan::select('nama_lengkap', 'email', 'no_telpon', 'no_telpon_perusahaan')->where('nama_lengkap', $header->created_by)->first();
            if ($pic) {
                $pic->no_telpon = !empty($pic->no_telpon_perusahaan) ? $pic->no_telpon_perusahaan : $pic->no_telpon;
            }
            foreach ($namaPelanggan as $value) {
                $tempPerushaan[] = $value->nama_pelanggan . ' [' . $value->id_pelanggan . ']';
            }
            $header->perusahaan = array_unique($tempPerushaan);

            return response()->json([
                'email' => $header->email,
                'message' => 'data hasbenn show',
                'perusahaan' => $header->perusahaan,
                'is_cheklist' => $header->is_cheklist,
                'data_user' => $header,
                'dataaja' => $header->created_by,
                'pic' => $pic
            ], 200);
        } catch (\Exception $ex) {
            return response()->json([
                'message' => $ex->getMessage(),
                'status' => 500,
                'success' => false,
            ], 500);
        }
    }

    private function upsertInviteRecord($userId, $email, array $ids, Carbon $now)
    {
        $existing = DB::table('self_registration_customer')
            ->where(function ($q) use ($userId, $email) {
                $q->where('user_id', $userId)->orWhere('email', $email);
            })
            ->whereIn('status', ['pending', 'signed', 'expired'])
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $jsonIds = json_encode(array_values($ids));

        if ($existing) {
            DB::table('self_registration_customer')
                ->where('id', $existing->id)
                ->update([
                    'email' => $email,
                    'user_id' => $userId,
                    'is_self_registration' => false,
                    'id_pelanggan' => $jsonIds,
                    'status' => $existing->status === 'signed' ? 'signed' : 'pending',
                    'updated_at' => $now,
                ]);

            return (int) $existing->id;
        }

        $draftToken = hash('sha256', 'draft|' . $userId . '|' . $email . '|' . bin2hex(random_bytes(16)));

        return (int) DB::table('self_registration_customer')->insertGetId([
            'email' => $email,
            'token' => $draftToken,
            'link' => null,
            'id_pelanggan' => $jsonIds,
            'user_id' => $userId,
            'is_self_registration' => false,
            'status' => 'pending',
            'expired_at' => null,
            'last_sent_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function buildInviteLink($rawToken)
    {
        $base = rtrim((string) env('SELF_REGISTRATION_URL', env('PORTALV4', 'https://portal.intilab.com')), '/');
        $path = preg_match('#/public$#i', $base) ? '/registration/' : '/public/registration/';

        return $base . $path . $rawToken;
    }

    private function uniqueUsername($preferred, $email)
    {
        $portal = DB::connection('portal_customer');
        $preferred = trim((string) $preferred);
        if ($preferred !== '' && !$portal->table('users')->where('username', $preferred)->exists()) {
            return $preferred;
        }
        if (!$portal->table('users')->where('username', $email)->exists()) {
            return $email;
        }

        return $email . '.' . substr(bin2hex(random_bytes(3)), 0, 6);
    }

    private function occupiedCustomerCodes($exceptUserId = 0)
    {
        $occupied = [];
        $portalDb = env('DB_PORTAL_PELANGGAN', 'portal_pelanggan_intilab');

        $users = DB::table($portalDb . '.users')
            ->where('is_active', 1)
            ->when($exceptUserId > 0, function ($q) use ($exceptUserId) {
                $q->where('id', '!=', $exceptUserId);
            })
            ->get(['id_pelanggan']);

        foreach ($users as $user) {
            foreach ($this->decodeIds($user->id_pelanggan) as $code) {
                $occupied[$code] = true;
            }
        }

        $busy = DB::table('self_registration_customer')
            ->where('status', 'signed')
            ->when($exceptUserId > 0, function ($q) use ($exceptUserId) {
                $q->where(function ($inner) use ($exceptUserId) {
                    $inner->whereNull('user_id')
                        ->orWhere('user_id', '!=', $exceptUserId);
                });
            })
            ->get(['id_pelanggan']);

        foreach ($busy as $row) {
            foreach ($this->decodeIds($row->id_pelanggan) as $code) {
                $occupied[$code] = true;
            }
        }

        $pendingOthers = DB::table('self_registration_customer')
            ->where('status', 'pending')
            ->when($exceptUserId > 0, function ($q) use ($exceptUserId) {
                $q->where(function ($inner) use ($exceptUserId) {
                    $inner->whereNull('user_id')
                        ->orWhere('user_id', '!=', $exceptUserId);
                });
            })
            ->get(['id_pelanggan']);

        foreach ($pendingOthers as $row) {
            foreach ($this->decodeIds($row->id_pelanggan) as $code) {
                $occupied[$code] = true;
            }
        }

        return $occupied;
    }

    private function decodeIds($raw)
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('strval', $raw)));
        }

        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
    }
}
