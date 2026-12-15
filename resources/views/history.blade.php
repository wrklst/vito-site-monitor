{{-- The last day of a site, one cell per hour, the newest on the right. --}}
<div @class(['history', 'wide' => $wide ?? false]) role="img"
     aria-label="{{ 'Last 24 hours: '.array_sum(array_column($hours, 'ok')).' '.Str::plural('check', array_sum(array_column($hours, 'ok'))).' fine, '.array_sum(array_column($hours, 'failed')).' failed' }}">
    @foreach ($hours as $hour)
        <span @class(['h-ok' => $hour['ok'] > 0 && $hour['failed'] === 0, 'h-bad' => $hour['failed'] > 0 && $hour['failed'] >= $hour['ok'], 'h-mixed' => $hour['failed'] > 0 && $hour['failed'] < $hour['ok']])
              title="{{ $hour['from']->copy()->setTimezone(config('app.timezone', 'UTC'))->format('D H:i').': '.($hour['ok'] + $hour['failed'] === 0 ? 'no checks' : $hour['ok'].' fine, '.$hour['failed'].' failed') }}"></span>
    @endforeach
</div>
