@php
    $accent = $letterhead['accent_color'] ?? '#12305c';
    $border = ($letterhead['border_style'] ?? 'double') === 'double' ? '3px double '.$accent : '2px solid '.$accent;
    $logo = $letterhead['logo_data_uri'] ?? null;
    $centerLogo = ($letterhead['logo_position'] ?? 'left') === 'center';
@endphp
<div style="border-bottom: {{ $border }}; padding-bottom: 10px; margin-bottom: 14px;">
    @if ($logo && $centerLogo)
        <div style="text-align: center; margin-bottom: 6px;">
            <img src="{{ $logo }}" alt="Logo" style="max-height: 54px; max-width: 120px;">
        </div>
    @endif
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            @if ($logo && ! $centerLogo)
                <td style="width: 68px; vertical-align: middle; text-align: left; padding: 0;">
                    <img src="{{ $logo }}" alt="Logo" style="max-height: 58px; max-width: 60px;">
                </td>
            @endif
            <td style="vertical-align: middle; text-align: center; padding: 0 6px;">
                @if (! empty($letterhead['parent_organization']))
                    <div style="font-size: 9px; letter-spacing: 0.5px; color: #475569; margin-bottom: 1px;">{{ $letterhead['parent_organization'] }}</div>
                @endif
                <div style="font-size: 13.5px; font-weight: bold; color: {{ $accent }}; line-height: 1.25;">{{ $letterhead['resolved_title'] }}</div>
                @if (! empty($letterhead['resolved_subhead']))
                    <div style="font-size: 10.5px; font-weight: bold; color: #1c2536; margin-top: 2px;">{{ $letterhead['resolved_subhead'] }}</div>
                @endif
                @if (! empty($letterhead['resolved_address']))
                    <div style="font-size: 8.5px; color: #5a6880; margin-top: 3px;">{{ $letterhead['resolved_address'] }}</div>
                @endif
                @if (! empty($letterhead['resolved_contact']))
                    <div style="font-size: 8px; color: #5a6880;">{{ $letterhead['resolved_contact'] }}</div>
                @endif
            </td>
            @if ($logo && ! $centerLogo)
                <td style="width: 68px; padding: 0;"></td>
            @endif
        </tr>
    </table>
</div>
