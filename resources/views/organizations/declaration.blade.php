{{--
    The signed declaration of a distributor, as it was shown when signed.

    Evidence rather than a pretty page: it names the company by every detail
    the application gave, carries the wording word for word, and ends with
    who signed, when and from where.

    Written for dompdf: tables, inline-friendly styles, points and the
    DejaVu fonts, because nothing else survives the renderer.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Declaration') }} — {{ $organization->legal_name ?? $organization->name }}</title>
    <style>
        @page { margin: 18mm 16mm 20mm; }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 9.5pt;
            line-height: 1.5;
            color: #111;
        }

        .brand-logo { height: 9mm; margin-bottom: 8mm; }

        h1 { font-size: 16pt; margin: 0 0 4pt; }
        h2 { font-size: 12pt; margin: 14pt 0 6pt; }
        p { margin: 0 0 6pt; }
        ol { padding-left: 14pt; }
        li { margin-bottom: 5pt; }

        .muted { color: #555; }

        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; vertical-align: top; padding: 3pt 6pt 3pt 0; }
        .facts th { width: 34%; font-weight: normal; color: #555; }

        .signature {
            margin-top: 16pt;
            border: 0.75pt solid #999;
            padding: 8pt 10pt;
            page-break-inside: avoid;
        }
    </style>
</head>
<body>
    <img class="brand-logo" src="{{ public_path('brand/headerlogo_farbig_hell.png') }}" alt="Swiss Product Seal">

    <h1>{{ __('Distributor declaration') }}</h1>
    <p class="muted">{{ __('Version :version', ['version' => $declaration->contract_version]) }}</p>

    <h2>{{ __('Company') }}</h2>
    <table class="facts">
        <tr><th>{{ __('Legal name') }}</th><td>{{ $organization->legal_name }}</td></tr>
        <tr><th>{{ __('Trading name') }}</th><td>{{ $organization->name }}</td></tr>
        <tr><th>{{ __('Legal form') }}</th><td>{{ $organization->legal_form?->label() }}</td></tr>
        <tr><th>{{ __('Company number (UID)') }}</th><td>{{ $organization->registration_number }}</td></tr>
        <tr><th>{{ __('VAT number') }}</th><td>{{ $organization->vat_number }}</td></tr>
        <tr>
            <th>{{ __('Address') }}</th>
            <td>
                {{ $organization->street }}<br>
                @if ($organization->address_line_2)
                    {{ $organization->address_line_2 }}<br>
                @endif
                {{ $organization->postal_code }} {{ $organization->city }}<br>
                {{ $organization->country?->label() }}
            </td>
        </tr>
        <tr><th>{{ __('Email') }}</th><td>{{ $organization->email }}</td></tr>
        <tr><th>{{ __('Phone') }}</th><td>{{ $organization->phone }}</td></tr>
    </table>

    {!! $wording !!}

    <div class="signature">
        <table class="facts">
            <tr><th>{{ __('Signed by') }}</th><td>{{ $declaration->signer_name }}</td></tr>
            <tr><th>{{ __('Role') }}</th><td>{{ $declaration->signer_role }}</td></tr>
            <tr><th>{{ __('Signed at') }}</th><td>{{ $declaration->accepted_at->timezone(config('app.timezone'))->format('d.m.Y H:i:s T') }}</td></tr>
            <tr><th>{{ __('IP address') }}</th><td>{{ $declaration->ip_address }}</td></tr>
        </table>
    </div>
</body>
</html>
