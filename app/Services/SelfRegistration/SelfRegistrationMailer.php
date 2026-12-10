<?php

namespace App\Services\SelfRegistration;

use App\Services\SendEmail;

class SelfRegistrationMailer
{
    public function send($to, $namaPic, $link, array $bcc = [])
    {
        $nama = $namaPic !== '' ? $namaPic : 'Bapak/Ibu';
        $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
        $safeNama = htmlspecialchars($nama, ENT_QUOTES, 'UTF-8');

        $body = '<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<title>Lanjutkan Pendaftaran Portal Pelanggan Intilab</title>
<style type="text/css">
html, body { margin: 0 !important; padding: 0 !important; width: 100% !important; }
body, table, td, a { -webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%; }
table, td { mso-table-lspace: 0pt; mso-table-rspace: 0pt; }
img { -ms-interpolation-mode: bicubic; border: 0; height: auto; line-height: 100%; outline: none; text-decoration: none; }
table { border-collapse: collapse !important; }
a[x-apple-data-detectors] { color: inherit !important; text-decoration: none !important; }
u + #body a { color: inherit; text-decoration: none; }
#MessageViewBody a { color: inherit; text-decoration: none; }
@media only screen and (max-width: 620px) {
  .email-outer { padding: 12px 0 !important; }
  .email-card { width: 100% !important; max-width: 100% !important; border-radius: 14px !important; }
  .email-pad { padding: 22px 18px !important; }
  .email-foot { padding: 16px 18px 20px !important; }
  .email-hello { font-size: 22px !important; line-height: 1.35 !important; }
  .email-copy { font-size: 15px !important; }
  .email-btn { display: block !important; width: 100% !important; max-width: 100% !important; box-sizing: border-box !important; text-align: center !important; padding: 14px 18px !important; }
  .email-link { font-size: 12px !important; }
}
</style>
</head>
<body id="body" style="margin:0;padding:0;background:#f6eee6;width:100%;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">
Lanjutkan pembuatan akun Portal Pelanggan Intilab. Tautan berlaku 24 jam.
</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f6eee6;width:100%;">
<tr>
<td class="email-outer" align="center" style="padding:24px 12px;">
<table role="presentation" class="email-card" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:560px;background:#fffdf9;border:1px solid #eadfd4;border-radius:18px;overflow:hidden;">
<tr>
<td class="email-pad" style="padding:28px 28px 20px;background:#f6eee6;border-bottom:1px solid #eadfd4;">
<table role="presentation" cellspacing="0" cellpadding="0" border="0">
<tr>
<td valign="middle" width="40" style="width:40px;">
<div style="width:40px;height:40px;border-radius:14px;background:#f4ddd4;text-align:center;line-height:40px;font-family:Georgia,Times,serif;font-size:18px;color:#b85c4a;">&#9993;</div>
</td>
<td valign="middle" style="padding-left:12px;font-family:Arial,Helvetica,sans-serif;">
<div style="font-size:15px;font-weight:bold;color:#3a322c;line-height:1.3;">Portal Pelanggan Intilab</div>
<div style="font-size:12px;color:#74675c;padding-top:2px;">Email otomatis · jangan dibalas</div>
</td>
</tr>
</table>
</td>
</tr>
<tr>
<td class="email-pad" style="padding:28px;font-family:Georgia,Times,serif;color:#3a322c;">
<p class="email-hello" style="margin:0 0 14px;font-size:22px;line-height:1.4;color:#3a322c;">Halo, ' . $safeNama . '.</p>
<p class="email-copy" style="margin:0 0 16px;font-size:15px;line-height:1.7;color:#3a322c;">Kami menerima permintaan untuk membuat akun Portal Pelanggan Intilab dengan alamat email ini.</p>
<p class="email-copy" style="margin:0 0 16px;font-size:15px;line-height:1.7;color:#3a322c;">Silakan lanjutkan pendaftaran melalui tombol di bawah. Tautan berlaku 24 jam dan hanya dapat digunakan untuk menyelesaikan pendaftaran.</p>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:8px 0 8px;">
<tr>
<td style="background:#efe4d8;border-radius:999px;padding:6px 12px;font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#74675c;">Berlaku 24 jam</td>
</tr>
</table>
<table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin:16px 0 22px;">
<tr>
<td>
<a class="email-btn" href="' . $safeLink . '" style="display:inline-block;background:#c96b5a;color:#fffaf7;text-decoration:none;font-family:Arial,Helvetica,sans-serif;font-size:14px;font-weight:bold;border-radius:999px;padding:13px 22px;line-height:1.3;">Lanjutkan pendaftaran</a>
</td>
</tr>
</table>
<p class="email-link" style="margin:0 0 8px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#74675c;">Jika tombol tidak dapat dibuka, salin tautan berikut ke peramban Anda.</p>
<p class="email-link" style="margin:0 0 20px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#74675c;background:#f6eee6;border:1px solid #eadfd4;border-radius:12px;padding:12px 14px;word-break:break-all;">
<a href="' . $safeLink . '" style="color:#b85c4a;text-decoration:underline;word-break:break-all;">' . $safeLink . '</a>
</p>
<p class="email-copy" style="margin:0 0 16px;font-size:14px;line-height:1.7;color:#74675c;">Jika Anda tidak mengajukan permintaan ini, abaikan email ini. Tidak ada perubahan yang akan dilakukan pada data Anda.</p>
<p style="margin:8px 0 16px;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#74675c;">Email ini dikirim secara otomatis. Mohon tidak membalas.</p>
<p style="margin:0;font-size:15px;line-height:1.7;color:#3a322c;"><strong style="font-weight:bold;">Portal Pelanggan Intilab</strong><br>PT Inti Surya Laboratorium</p>
</td>
</tr>
<tr>
<td class="email-foot" style="padding:16px 28px 22px;border-top:1px solid #eadfd4;font-family:Arial,Helvetica,sans-serif;font-size:11px;line-height:1.6;color:#74675c;">
Ruko Icon Business Park Blok O No. 5–6, Jl. Raya Cisauk, Tangerang 15345<br>
www.intilab.com · contact@intilab.com
</td>
</tr>
</table>
</td>
</tr>
</table>
</body>
</html>';

        return SendEmail::where('to', $to)
            ->where('bcc', $bcc)
            ->where('subject', 'Lanjutkan Pendaftaran Portal Pelanggan Intilab')
            ->where('body', $body)
            ->send();
    }
}
