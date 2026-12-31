<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>@yield('judul')</title>
</head>
<body style="margin:0;padding:0;background-color:#ECEEE7;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ECEEE7" style="background-color:#ECEEE7;">
<tr>
<td align="center" style="padding:28px 14px;">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.45;color:#11130F;text-align:left;">
<tr>
<td bgcolor="#11130F" style="background-color:#11130F;font-size:0;line-height:0;">
<img src="{{ $message->embed(resource_path('gambar/kop-email.png')) }}" width="600" alt="Creator Assistant" style="display:block;width:100%;max-width:600px;height:auto;border:0;font-size:16px;line-height:1.4;color:#F2F4EC;">
</td>
</tr>
<tr>
<td bgcolor="#11130F" style="background-color:#11130F;padding:0 24px 24px;">
<h1 style="margin:0;font-size:26px;line-height:1.2;color:#C8F532;">@yield('judul')</h1>
</td>
</tr>
<tr>
<td bgcolor="#FFFFFF" style="background-color:#FFFFFF;padding:24px;word-break:break-word;">
@yield('isi')
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
