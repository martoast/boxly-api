<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Boxly</title>
<style>html{background:#fff;color-scheme:light}body{font-family:-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#0f172a;max-width:420px;margin:18vh auto 0;padding:0 24px;text-align:center}h1{font-size:26px}p{color:#475569;font-size:17px;line-height:1.5}button{margin-top:20px;width:100%;height:56px;border:0;border-radius:16px;background:#2563ab;color:#fff;font-size:18px;font-weight:700}</style></head>
<body>
@if($done)
    <h1>Listo</h1><p>Ya no te enviaremos correos de ofertas. Los avisos de tus envíos sí te seguirán llegando.</p>
@else
    <h1>¿Dejar de recibir correos de ofertas?</h1><p>Los avisos de tus envíos sí te seguirán llegando.</p>
    <form method="post" action="/campaign/unsubscribe/{{ $token }}"><button type="submit">Sí, dejar de recibirlos</button></form>
@endif
</body>
</html>
