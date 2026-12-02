<!DOCTYPE html>
<html lang="{{ $language }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $report->displayTitle() }} — {{ $language === 'tl' ? 'Tagalog' : 'English' }}</title>
<style>
  @page { size: A4; margin: 16mm; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "DejaVu Sans", Arial, sans-serif; background: #fff; }
  .sheet { padding: 0; }
  @include('admin.harvests.generated.partials.report-paper-styles')

  .pdf-report .rp-document { display: block; }
  .pdf-report .rp-sheet-frame { width: auto; height: auto; margin: 0; overflow: visible; }
  .pdf-report .rp-sheet {
    display: block; width: auto; min-height: 0; margin: 0; padding: 0;
    border: 0; border-radius: 0; box-shadow: none;
  }
  .pdf-report .rp-sheet-frame:not(:last-child) .rp-sheet { page-break-after: always; }
  .pdf-report .rp-header { display: block; position: relative; min-height: 58px; }
  .pdf-report .rp-logo { float: left; margin-right: 12px; }
  .pdf-report .rp-org { display: block; margin-right: 105px; }
  .pdf-report .rp-date { position: absolute; top: 0; right: 0; width: 96px; }
  .pdf-report .rp-title-row { display: block; }
  .pdf-report .rp-figures { display: block; }
  .pdf-report .rp-figure {
    display: inline-block; width: 32%; margin: 0 0.5% 8px;
    vertical-align: top;
  }
  .pdf-report .rp-chart-grid { display: block; }
  .pdf-report .rp-chart-card {
    display: block; width: 100%; margin-bottom: 12px;
    break-inside: auto; page-break-inside: auto;
  }
  .pdf-report .rp-hbar-row { display: block; width: 100%; }
  .pdf-report .rp-hbar-label,
  .pdf-report .rp-hbar-track,
  .pdf-report .rp-hbar-value { display: inline-block; vertical-align: middle; }
  .pdf-report .rp-hbar-label { width: 23%; }
  .pdf-report .rp-hbar-track { width: 46%; }
  .pdf-report .rp-hbar-value { width: 28%; }
  .pdf-report .rp-attestation { display: block; width: 100%; }
  .pdf-report .rp-attestation > div { display: inline-block; width: 49%; vertical-align: top; }
  .pdf-report .rp-running-head { display: table; width: 100%; }
  .pdf-report .rp-running-head strong,
  .pdf-report .rp-running-head span { display: table-cell; width: 50%; }
  .pdf-report .rp-legend { display: block; text-align: center; }
  .pdf-report .rp-legend span { display: inline-block; }
</style>
</head>
<body class="pdf-report">
<div class="sheet">
  @include('admin.harvests.generated.partials.report-paper', [
    'language' => $language,
    'visual' => $visual,
  ])
</div>
</body>
</html>
