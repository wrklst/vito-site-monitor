@if (session('site-monitor.error'))
    <p class="notice error" role="alert">{{ session('site-monitor.error') }}</p>
@endif
@if (session('site-monitor.status') || $working)
    <p class="notice" role="status">{{ session('site-monitor.status') ?? 'Sites are being checked. This page refreshes until the answers are there.' }}</p>
@endif
