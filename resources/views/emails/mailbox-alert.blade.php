@extends('emails.layout')

@section('subject', $subject)

@section('content')
    <h2 style="margin: 0 0 12px;">{{ $subject }}</h2>
    @if($counts)
        <table role="presentation" style="width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 16px; table-layout: fixed;">
            <tr>
                @foreach($counts as $label => $n)
                    <td style="padding: 10px 4px; text-align: center; vertical-align: top; background: #f8f9fa; border-radius: 8px;">
                        <div style="margin: 0; font-size: 13px; color: #666;">{{ $label }}</div>
                        <div style="margin: 0; font-size: 28px; line-height: 1.2; font-weight: 700; color: #222;">{{ $n }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif
    @foreach($lines as $line)
        <p style="margin: 0 0 12px;">{{ $line }}</p>
    @endforeach
    @if($receipts)
        <p style="margin: 0 0 4px; font-weight: 600;">Recibos</p>
        <ul style="margin: 0 0 16px; padding-left: 20px;">
            @foreach($receipts as $r)<li>{{ $r }}</li>@endforeach
        </ul>
    @endif
    @if($missing)
        <p style="margin: 0 0 4px; font-weight: 600;">Avisados y no escaneados</p>
        <ul style="margin: 0 0 16px; padding-left: 20px;">
            @foreach($missing as $m)<li style="font-family: Menlo, Consolas, monospace; font-size: 14px; word-break: break-all;">{{ $m }}</li>@endforeach
        </ul>
    @endif
    <div style="margin: 20px 0;"><a href="{{ $url }}" class="button" style="margin: 0;">{{ $button }}</a></div>
@endsection
