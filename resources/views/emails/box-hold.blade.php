@extends('emails.layout')

@section('subject', 'Revisar: puede que no se pueda enviar')

@section('content')
    <h2 style="margin: 0 0 12px;">Revisar: puede que no se pueda enviar</h2>
    <p style="margin: 0 0 16px;">Al empacar se marcó esta caja para revisarla. Una persona decide si se envía. Mientras tanto no se le avisa al cliente y no ve esas fotos.</p>
    <table role="presentation" style="width: 100%; border-collapse: collapse; margin: 0 0 16px;">
        @foreach($rows as $label => $value)
            <tr>
                <td style="padding: 6px 12px 6px 0; color: #666; vertical-align: top; width: 80px;">{{ $label }}</td>
                <td style="padding: 6px 0; font-weight: 600; color: #222;">{{ $value }}</td>
            </tr>
        @endforeach
    </table>
    <div style="margin: 20px 0;"><a href="{{ $url }}" class="button" style="margin: 0;">Ver las fotos y decidir</a></div>
@endsection
