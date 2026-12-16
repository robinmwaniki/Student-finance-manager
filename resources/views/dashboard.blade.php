@extends('layouts.app')
@section('title', 'Dashboard')
@section('heading', 'Financial overview')
@section('content')
<div class="card" style="margin-bottom:18px">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap">
        <div><div class="eyebrow">Selected reporting period</div><h2 class="section-heading" style="margin:5px 0 0">{{ $monthLabel }}</h2></div>
        <form method="GET" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <label for="month" class="muted" style="font-size:12px">Month</label>
            <input id="month" name="month" type="month" value="{{ $month }}" required>
            <button class="btn btn-small" type="submit">Apply</button>
        </form>
    </div>
    <div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap">
        <a class="btn btn-light btn-small" href="{{ route('dashboard', ['month' => \Carbon\CarbonImmutable::parse($month.'-01')->subMonth()->format('Y-m')]) }}">← {{ \Carbon\CarbonImmutable::parse($month.'-01')->subMonth()->format('M Y') }}</a>
        <a class="btn btn-light btn-small" href="{{ route('dashboard', ['month' => \Carbon\CarbonImmutable::parse($month.'-01')->addMonth()->format('Y-m')]) }}">{{ $nextMonthLabel }} →</a>
    </div>
</div>


@if($dashboardPreferences['show_daily_quote'] || $dashboardPreferences['show_weather'])
<div class="grid two-col" style="margin-bottom:18px">
    @if($dashboardPreferences['show_daily_quote'])
    <section class="card">
        <div class="eyebrow">Daily reminder · {{ $dailyQuote['date'] }}</div>
        <h2 class="section-heading" style="margin:7px 0">{{ $dailyQuote['text'] }}</h2>
        <p class="muted" style="font-size:10px;margin:0">{{ $dailyQuote['attribution'] }}</p>
        <a class="btn btn-light btn-small" href="{{ route('market.index') }}" style="margin-top:12px">Kenya and market information</a>
    </section>
    @endif
    @if($dashboardPreferences['show_weather'])
    <section class="card">
        <h2 class="section-heading">Weather · optional</h2>
        <p class="muted" style="font-size:11px">Search for a city or request browser location only when you choose. No location is requested automatically.</p>
        <form id="dashboard-weather-search" style="display:flex;gap:8px">
            <input name="location" type="text" maxlength="120" placeholder="e.g. Nairobi" required style="min-width:0;flex:1">
            <button class="btn btn-small" type="submit">Get weather</button>
        </form>
        <button class="btn btn-light btn-small" type="button" id="dashboard-weather-location" style="margin-top:8px">Use my location</button>
        <div id="dashboard-weather-result" class="muted" style="font-size:11px;margin-top:10px" aria-live="polite"></div>
    </section>
    @endif
</div>
@endif

<div class="grid stats" style="margin-bottom:18px">
    <section class="card"><div class="stat-label">Income</div><div class="stat-value">{{ $reportingCurrency }} {{ $totalIncome }}</div>
        <div class="stat-note">Received during {{ $monthLabel }}</div>
        @if($comparison['income']['percentage'] === null)<small class="muted">No previous-month baseline</small>@else<small class="muted">{{ $comparison['income']['difference'] >= 0 ? '▲' : '▼' }} {{ $reportingCurrency }} {{ \App\Support\Money::fromMinorUnits(abs(\App\Support\Money::toMinorUnits($comparison['income']['difference']))) }} ({{ number_format($comparison['income']['percentage'], 1) }}%) vs {{ $previousMonthLabel }}</small>@endif
    </section>
    <section class="card"><div class="stat-label">Expenses</div><div class="stat-value">{{ $reportingCurrency }} {{ $totalExpenses }}</div>
        <div class="stat-note">Spent during {{ $monthLabel }}</div>
        @if($comparison['expenses']['percentage'] === null)<small class="muted">No previous-month baseline</small>@else<small class="muted">{{ $comparison['expenses']['difference'] >= 0 ? '▲' : '▼' }} {{ $reportingCurrency }} {{ \App\Support\Money::fromMinorUnits(abs(\App\Support\Money::toMinorUnits($comparison['expenses']['difference']))) }} ({{ number_format($comparison['expenses']['percentage'], 1) }}%) vs {{ $previousMonthLabel }}</small>@endif
    </section>
    <section class="card"><div class="stat-label">Savings contributions</div><div class="stat-value">{{ $reportingCurrency }} {{ $totalSavings }}</div>
        <div class="stat-note">Saved during {{ $monthLabel }}</div>
        @if($comparison['savings']['percentage'] === null)<small class="muted">No previous-month baseline</small>@else<small class="muted">{{ $comparison['savings']['difference'] >= 0 ? '▲' : '▼' }} {{ $reportingCurrency }} {{ \App\Support\Money::fromMinorUnits(abs(\App\Support\Money::toMinorUnits($comparison['savings']['difference']))) }} ({{ number_format($comparison['savings']['percentage'], 1) }}%) vs {{ $previousMonthLabel }}</small>@endif
    </section>
    <section class="card"><div class="stat-label">Budget limits</div><div class="stat-value">{{ $reportingCurrency }} {{ $totalBudget }}</div><div class="stat-note">Total category limits for the month</div></section>
    <section class="card"><div class="stat-label">Available balance</div><div class="stat-value" style="color:{{ $netBalance >= 0 ? '#16835b' : '#c24141' }}">{{ $reportingCurrency }} {{ $netBalance }}</div><div class="stat-note">Income less expenses and savings</div></section>
</div>

<div class="grid {{ $dashboardPreferences['show_forecast'] ? 'two-col' : '' }}" style="margin-top:0;margin-bottom:18px">
    @if($dashboardPreferences['show_forecast'])
    <section class="card">
        <h2 class="section-heading">Cash-flow estimate · {{ $forecastMonthLabel }}</h2>
        <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:12px">
            <div>
                <div class="stat-label">Estimated income</div>
                @if($forecast['income'] !== null)
                    <div class="stat-value" style="font-size:19px">{{ $reportingCurrency }} {{ $forecast['income'] }}</div>
                @else
                    <div class="stat-value muted" style="font-size:16px">Unavailable</div>
                @endif
                <small class="muted" style="font-size:10px">{{ $forecastCoverage['income']['months_with_records'] }}/3 months with records · {{ $forecastCoverage['income']['level'] === 'full' ? 'Full coverage' : ($forecastCoverage['income']['level'] === 'limited' ? 'Limited coverage' : 'Insufficient history') }}</small>
            </div>
            <div>
                <div class="stat-label">Estimated expenses</div>
                @if($forecast['expenses'] !== null)
                    <div class="stat-value" style="font-size:19px">{{ $reportingCurrency }} {{ $forecast['expenses'] }}</div>
                @else
                    <div class="stat-value muted" style="font-size:16px">Unavailable</div>
                @endif
                <small class="muted" style="font-size:10px">{{ $forecastCoverage['expenses']['months_with_records'] }}/3 months with records · {{ $forecastCoverage['expenses']['level'] === 'full' ? 'Full coverage' : ($forecastCoverage['expenses']['level'] === 'limited' ? 'Limited coverage' : 'Insufficient history') }}</small>
            </div>
            <div>
                <div class="stat-label">Estimated savings</div>
                @if($forecast['savings'] !== null)
                    <div class="stat-value" style="font-size:19px">{{ $reportingCurrency }} {{ $forecast['savings'] }}</div>
                @else
                    <div class="stat-value muted" style="font-size:16px">Unavailable</div>
                @endif
                <small class="muted" style="font-size:10px">{{ $forecastCoverage['savings']['months_with_records'] }}/3 months with records · {{ $forecastCoverage['savings']['level'] === 'full' ? 'Full coverage' : ($forecastCoverage['savings']['level'] === 'limited' ? 'Limited coverage' : 'Insufficient history') }}</small>
            </div>
            <div>
                <div class="stat-label">Average budget limits</div>
                @if($forecast['budget'] !== null)
                    <div class="stat-value" style="font-size:19px">{{ $reportingCurrency }} {{ $forecast['budget'] }}</div>
                @else
                    <div class="stat-value muted" style="font-size:16px">Unavailable</div>
                @endif
                <small class="muted" style="font-size:10px">{{ $forecastCoverage['budget']['months_with_records'] }}/3 months with records · {{ $forecastCoverage['budget']['level'] === 'full' ? 'Full coverage' : ($forecastCoverage['budget']['level'] === 'limited' ? 'Limited coverage' : 'Insufficient history') }}</small>
            </div>
            <div>
                <div class="stat-label">Estimated net balance</div>
                @if($forecast['balance'] !== null)
                    <div class="stat-value" style="font-size:19px;color:{{ $forecast['balance'] >= 0 ? '#16835b' : '#c24141' }}">{{ $reportingCurrency }} {{ $forecast['balance'] }}</div>
                @else
                    <div class="stat-value muted" style="font-size:16px">Unavailable</div>
                @endif
                <small class="muted" style="font-size:10px">{{ $forecastCoverage['balance']['months_with_records'] }}/3 months with records · {{ $forecastCoverage['balance']['level'] === 'full' ? 'Full coverage' : ($forecastCoverage['balance']['level'] === 'limited' ? 'Limited coverage' : 'Insufficient history') }}</small>
            </div>
        </div>
        <p class="muted" style="font-size:11px;line-height:1.6;margin:14px 0 0">Estimate for {{ $forecastMonthLabel }}, not an actual result. Based on the three months before the selected month ({{ $forecastBasis }}). At least 2 of 3 months must contain records for a metric; months without records are treated as {{ $reportingCurrency }} 0.00. Coverage shows record presence, not proof that every transaction was captured. No growth or seasonal adjustment is assumed.</p>
    </section>
    <section class="card">
        <h2 class="section-heading">Recurring schedule projection · {{ $forecastMonthLabel }}</h2>
        @if(!$recurringProjection['available'])
            <p class="muted" style="font-size:12px;line-height:1.6">{{ $recurringProjection['note'] }}</p>
        @else
            @forelse($recurringProjection['currency_partitions'] as $partition)
                <div style="padding:12px 0;border-top:1px solid #edf0f5">
                    <h3 style="font-size:13px;margin:0 0 10px">{{ $partition['currency'] }} projection</h3>
                    <div class="grid" style="grid-template-columns:repeat(2,minmax(0,1fr));gap:10px">
                        <div><div class="stat-label">Scheduled income</div><div class="stat-value" style="font-size:18px">{{ $partition['currency'] }} {{ $partition['income'] }}</div></div>
                        <div><div class="stat-label">Scheduled expenses</div><div class="stat-value" style="font-size:18px">{{ $partition['currency'] }} {{ $partition['expenses'] }}</div></div>
                        <div><div class="stat-label">Recurring net</div><div class="stat-value" style="font-size:18px;color:{{ $partition['net_is_non_negative'] ? '#16835b' : '#c24141' }}">{{ $partition['currency'] }} {{ $partition['net'] }}</div></div>
                        <div><div class="stat-label">Occurrences</div><div class="stat-value" style="font-size:18px">{{ $partition['occurrence_count'] }}</div></div>
                    </div>
                    <p class="muted" style="font-size:10px;margin:8px 0 0">{{ $partition['schedule_count'] }} active schedule(s) evaluated · {{ $partition['occurrence_count'] }} projected occurrence(s)</p>
                    @if($partition['items'] !== [])
                        <div style="margin-top:12px">
                            @foreach($partition['items'] as $item)
                                <div style="padding:9px 0;border-top:1px solid #edf0f5">
                                    <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
                                        <strong style="font-size:12px">{{ $item['label'] }}</strong>
                                        <span style="font-size:11px;font-weight:700">{{ $partition['currency'] }} {{ $item['total'] }}</span>
                                    </div>
                                    <div class="muted" style="font-size:10px;margin-top:4px">{{ ucfirst($item['type']) }} · {{ ucfirst($item['frequency']) }} · {{ $item['occurrences'] }} occurrence(s) · {{ $item['first_due'] }} to {{ $item['last_due'] }}</div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <p class="muted" style="font-size:11px;margin:12px 0 0">No active recurring schedule has an occurrence in this month.</p>
            @endforelse
            @if($recurringProjection['truncated'])
                <p style="font-size:11px;color:#b7791f;margin:10px 0 0">Partial totals: more than 500 active schedules exist.</p>
            @endif
            <p class="muted" style="font-size:10px;line-height:1.5;margin:10px 0 0">{{ $recurringProjection['note'] }} These amounts are separate from the historical-average estimate and are not confirmed cash movement.</p>
        @endif
    </section>
    @endif
    <section class="card">
        <h2 class="section-heading">Budget alerts</h2>
        @forelse($budgetAlerts as $alert)
            <div style="padding:11px 0;border-bottom:1px solid #f0f2f6">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:center"><strong style="font-size:12px">{{ $alert->category }}</strong><span style="font-size:11px;font-weight:700;color:{{ $alert->level === 'exceeded' ? '#b42318' : '#b7791f' }}">{{ $alert->level === 'exceeded' ? 'Over budget' : 'Near limit' }} · {{ number_format($alert->usage, 1) }}%</span></div>
                <div style="height:7px;background:#edf0f5;border-radius:8px;overflow:hidden;margin:8px 0"><div style="height:100%;width:{{ min(100, max(0, $alert->usage)) }}%;background:{{ $alert->level === 'exceeded' ? '#b42318' : '#d97706' }}"></div></div>
                <small class="muted">Spent {{ $alert->currency }} {{ $alert->spent }} of {{ $alert->currency }} {{ $alert->budget }} · Remaining {{ $alert->currency }} {{ $alert->remaining }}</small>
            </div>
        @empty
            <p class="muted" style="font-size:12px">No budget alerts. Categories below 80% usage are not flagged.</p>
        @endforelse
        <a href="{{ route('budgets.index', ['month' => $month]) }}" class="btn btn-light btn-small" style="margin-top:12px">Manage budgets</a>
    </section>
</div>

@if($insightSignals !== [] || $insightCoverageNote)
<section class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Spending checks</h2>
    <p class="muted" style="font-size:11px">{{ $insightCoverageNote }}</p>
    @forelse($insightSignals as $signal)
        <article style="padding:12px 0;border-top:1px solid #edf0f5">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
                <div style="min-width:0;flex:1">
                    <strong style="font-size:13px">{{ $signal['title'] }}</strong>
                    <p class="muted" style="font-size:12px;line-height:1.6;margin:6px 0 0">{{ $signal['detail'] }}</p>
                </div>
                <form method="POST" action="{{ route('dashboard.insights.dismiss') }}">
                    @csrf
                    <input type="hidden" name="fingerprint" value="{{ $signal['fingerprint'] }}">
                    <input type="hidden" name="month" value="{{ $month }}">
                    <button class="btn btn-light btn-small" type="submit" aria-label="Dismiss {{ $signal['title'] }}">Dismiss</button>
                </form>
            </div>
        </article>
    @empty
        <p class="muted" style="font-size:12px;margin:8px 0 0">No spending signals met the conservative checks for this period. That does not guarantee that every entry is correct.</p>
    @endforelse
</section>
@endif

@if($financialRecommendations !== null)
<section class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Rule-based financial suggestions · {{ $financialRecommendations['period'] }}</h2>
    <p class="muted" style="font-size:11px;line-height:1.6">{{ $financialRecommendations['coverage_note'] }}</p>
    @if(!$financialRecommendations['available'])
        <p class="muted" style="font-size:12px;margin:10px 0 0">Suggestions are unavailable for this period.</p>
    @else
        @foreach($financialRecommendations['recommendations'] as $recommendation)
            <article style="padding:12px 0;border-top:1px solid #edf0f5">
                <strong style="font-size:13px">{{ $recommendation['title'] }}</strong>
                <p class="muted" style="font-size:12px;line-height:1.6;margin:6px 0 0">{{ $recommendation['detail'] }}</p>
            </article>
        @endforeach
        <p class="muted" style="font-size:10px;line-height:1.5;margin:8px 0 0">These deterministic suggestions use only recorded entries and fixed thresholds. They are not an affordability assessment or a guarantee; verify records and consider essential bills and debt obligations before acting.</p>
    @endif
</section>
@endif

<section class="card" style="margin-bottom:18px">
    <h2 class="section-heading">Daily cash flow · {{ $monthLabel }}</h2>
    <p class="muted" style="font-size:11px;margin-top:-8px">Daily income, expenses and savings recorded in the selected month.</p>
    <div style="height:300px;position:relative"><canvas id="dailyFinanceChart" role="img" aria-label="Daily income, expenses and savings chart for {{ $monthLabel }}"></canvas></div>
    <details style="margin-top:12px"><summary style="cursor:pointer;font-size:12px;font-weight:700;color:#52617a">View daily data table</summary>
        <div class="table-wrap" style="margin-top:10px"><table><thead><tr><th>Day</th><th>Income ({{ $reportingCurrency }})</th><th>Expenses ({{ $reportingCurrency }})</th><th>Savings ({{ $reportingCurrency }})</th></tr></thead><tbody>
        @foreach($dailyLabels as $index => $day)<tr><td>{{ $day }}</td><td>{{ $dailyIncome[$index] }}</td><td>{{ $dailyExpenses[$index] }}</td><td>{{ $dailySavings[$index] }}</td></tr>@endforeach
        </tbody></table></div>
    </details>
</section>

<div class="grid two-col" style="margin-top:0;margin-bottom:18px">
    <section class="card">
        <h2 class="section-heading">Expense categories</h2>
        @if($categoryBreakdown->isNotEmpty())
            <div style="height:250px;position:relative"><canvas id="categoryFinanceChart" role="img" aria-label="Expense totals by category for {{ $monthLabel }}"></canvas></div>
            <div class="table-wrap" style="margin-top:12px"><table><thead><tr><th>Category</th><th>Spent ({{ $reportingCurrency }})</th></tr></thead><tbody>
            @foreach($categoryBreakdown as $item)<tr><td>{{ $item->category }}</td><td class="amount">{{ $item->total }}</td></tr>@endforeach
            </tbody></table></div>
        @else
            <p class="muted" style="font-size:12px">No expenses recorded for this month yet.</p>
        @endif
    </section>
    <section class="card">
        <h2 class="section-heading">Month-over-month comparison</h2>
        <p class="muted" style="font-size:11px;margin-top:-8px">Selected month compared with {{ $previousMonthLabel }}.</p>
        <div class="table-wrap"><table><thead><tr><th>Metric</th><th>Previous</th><th>Selected</th><th>Change</th></tr></thead><tbody>
        @foreach(['income' => 'Income', 'expenses' => 'Expenses', 'savings' => 'Savings', 'budget' => 'Budget', 'balance' => 'Net balance'] as $key => $label)
            <tr><td>{{ $label }}</td><td>{{ $reportingCurrency }} {{ $previous[$key] }}</td><td>{{ $reportingCurrency }} {{ ($key === 'balance' ? $netBalance : ($key === 'income' ? $totalIncome : ($key === 'expenses' ? $totalExpenses : ($key === 'savings' ? $totalSavings : $totalBudget)))) }}</td>
            <td>@if($comparison[$key]['percentage'] === null)<span class="muted">New · no baseline</span>@else{{ $comparison[$key]['difference'] >= 0 ? '+' : '−' }}{{ $reportingCurrency }} {{ \App\Support\Money::fromMinorUnits(abs(\App\Support\Money::toMinorUnits($comparison[$key]['difference']))) }} ({{ number_format($comparison[$key]['percentage'], 1) }}%)@endif</td></tr>
        @endforeach
        </tbody></table></div>
    </section>
</div>

<section class="card">
    <h2 class="section-heading">Recent activity</h2>
    <div class="table-wrap"><table><thead><tr><th>Type</th><th>Description</th><th>Date</th><th>Amount ({{ $reportingCurrency }})</th></tr></thead><tbody>
    @forelse($recentActivity as $item)
        <tr><td>{{ $item['type'] }}</td><td>{{ $item['label'] }}</td><td>{{ $item['date']->format('d M Y') }}</td><td class="amount" style="color:{{ $item['type'] === 'Income' ? '#16835b' : '#475569' }}">{{ $item['type'] === 'Income' ? '+' : '−' }}{{ $item['amount'] }}</td></tr>
    @empty<tr><td colspan="4" class="muted">No financial activity yet. Add an income, expense or savings entry to get started.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection

@push('scripts')
<script>
(() => {
    const result = document.getElementById('dashboard-weather-result');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    if (!result) return;
    const requestWeather = async payload => {
        result.textContent = 'Loading weather…';
        try {
            const response = await fetch('/market/weather', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(payload)
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Weather is unavailable.');
            result.replaceChildren();
            const current = document.createElement('p');
            current.textContent = data.location + ' · ' + data.current.temperature_2m + '°C · Feels like ' + data.current.apparent_temperature + '°C · Observed ' + (data.current.time || data.fetched_at) + ' · ' + data.source;
            result.append(current);

            if (Array.isArray(data.daily) && data.daily.length) {
                const heading = document.createElement('strong');
                heading.textContent = '5-day outlook';
                result.append(heading);
                const days = document.createElement('ul');
                days.style.cssText = 'margin:6px 0;padding-left:18px;display:grid;gap:4px';
                data.daily.forEach(day => {
                    const item = document.createElement('li');
                    item.textContent = day.date + ': ' + day.temperature_min + '–' + day.temperature_max + '°C · rain chance ' + (day.precipitation_probability_max ?? '—') + '%';
                    days.append(item);
                });
                result.append(days);
            }

            if (data.air_quality) {
                const air = document.createElement('p');
                const quality = data.air_quality;
                air.textContent = 'Air quality · US AQI ' + (quality.us_aqi ?? 'unavailable') + ' (' + quality.category + ') · PM2.5 ' + (quality.pm2_5 ?? '—') + ' µg/m³ · PM10 ' + (quality.pm10 ?? '—') + ' µg/m³. Modelled forecast, not an official monitoring-station reading.';
                result.append(air);
            }
            const attribution = document.createElement('small');
            attribution.textContent = 'Weather and air-quality data: Open-Meteo · Forecast values are model-based.';
            result.append(attribution);
        } catch (error) {
            result.textContent = error.message;
        }
    };
    document.getElementById('dashboard-weather-search')?.addEventListener('submit', event => {
        event.preventDefault();
        requestWeather({ location: new FormData(event.currentTarget).get('location'), include_outlook: true });
    });
    document.getElementById('dashboard-weather-location')?.addEventListener('click', () => {
        if (!navigator.geolocation) {
            result.textContent = 'Location is not supported. Search for a city instead.';
            return;
        }
        result.textContent = 'Requesting location permission after your action…';
        navigator.geolocation.getCurrentPosition(
            position => requestWeather({ latitude: position.coords.latitude, longitude: position.coords.longitude, include_outlook: true }),
            () => { result.textContent = 'Location permission was denied or unavailable. Search for a city instead.'; },
            { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 }
        );
    });
})();
</script>
@endpush


@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
const chartOptions = { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false } };
// Chart.js needs JavaScript numbers; conversion here is display-only.
new Chart(document.getElementById('dailyFinanceChart'), {
    type: 'line',
    data: {
        labels: @json($dailyLabels),
        datasets: [
            { label: 'Income', data: @json(array_map(static fn (string $amount): float => (float) $amount, $dailyIncome)), borderColor: '#16835b', backgroundColor: '#16835b18', fill: true, tension: 0.25 },
            { label: 'Expenses', data: @json(array_map(static fn (string $amount): float => (float) $amount, $dailyExpenses)), borderColor: '#c24141', backgroundColor: '#c2414118', fill: true, tension: 0.25 },
            { label: 'Savings', data: @json(array_map(static fn (string $amount): float => (float) $amount, $dailySavings)), borderColor: '#5365b5', backgroundColor: '#5365b518', fill: true, tension: 0.25 }
        ]
    },
    options: { ...chartOptions, scales: { y: { beginAtZero: true, title: { display: true, text: '{{ $reportingCurrency }}' } }, x: { title: { display: true, text: 'Day of month' } } } }
});
@if($categoryBreakdown->isNotEmpty())
new Chart(document.getElementById('categoryFinanceChart'), {
    type: 'doughnut',
    data: { labels: @json($categoryBreakdown->pluck('category')->values()), datasets: [{ label: 'Expenses ({{ $reportingCurrency }})', data: @json($categoryBreakdown->pluck('total')->map(static fn (string $amount): float => (float) $amount)->values()) }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
});
@endif
</script>
@endpush
