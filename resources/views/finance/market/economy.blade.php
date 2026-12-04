<section class="card" style="margin-bottom:16px">
    <div class="eyebrow">Public data · no API key required</div>
    <h2 class="section-heading">Kenya economic indicators</h2>
    <p class="muted" style="font-size:11px;line-height:1.6">Annual macroeconomic context from the World Bank. These observations are published with a reporting lag and are not live market prices.</p>
    <div id="economy-status" class="muted" style="font-size:11px" aria-live="polite">Loading Kenya economic indicators…</div>
    <div id="economy-indicators" class="grid two-col" style="margin-top:12px"></div>
    <div id="economy-source" class="muted" style="font-size:10px;margin-top:10px"></div>
    <p class="muted" style="font-size:10px;line-height:1.5;margin-bottom:0">Source: <a href="https://data.worldbank.org/" target="_blank" rel="noopener noreferrer">World Bank Open Data</a>. Values may be revised. Informational context only; not a credit, lending or investment recommendation.</p>
</section>

@push('scripts')
<script>
(() => {
    const status = document.getElementById('economy-status');
    const list = document.getElementById('economy-indicators');
    const source = document.getElementById('economy-source');
    if (!status || !list) return;

    const number = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 });
    const render = async () => {
        try {
            const response = await fetch('/market/data/economy', {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.message || 'Economic indicators are unavailable.');

            list.replaceChildren();
            let available = 0;
            (data.indicators || []).forEach(item => {
                const card = document.createElement('article');
                card.className = 'card';
                card.style.cssText = 'padding:13px;box-shadow:none;border:1px solid var(--border, #edf0f5)';
                const title = document.createElement('div');
                title.className = 'eyebrow';
                title.textContent = item.name;
                const value = document.createElement('div');
                value.style.cssText = 'font-size:22px;font-weight:750;margin:7px 0';
                const detail = document.createElement('div');
                detail.className = 'muted';
                detail.style.cssText = 'font-size:10px;line-height:1.5';
                if (item.available && item.latest) {
                    available++;
                    if (item.key === 'remittances') {
                        value.textContent = 'US$ ' + number.format(item.latest.value / 1000000000) + 'B';
                    } else {
                        value.textContent = number.format(item.latest.value) + '%';
                    }
                    detail.textContent = item.description + ' · ' + item.latest.year + ' · ' + item.unit + (item.stale ? ' · cached observation' : '');
                } else {
                    value.textContent = 'Unavailable';
                    detail.textContent = item.description + ' · No recent observation returned';
                }
                card.append(title, value, detail);
                list.appendChild(card);
            });
            status.textContent = available + ' of ' + (data.indicators || []).length + ' indicators available · ' + data.frequency + ' data';
            source.textContent = data.source + ' · Retrieved ' + data.fetched_at + '. ' + data.disclaimer;
        } catch (error) {
            status.textContent = error.message || 'Economic indicators are temporarily unavailable.';
        }
    };

    render();
})();
</script>
@endpush
