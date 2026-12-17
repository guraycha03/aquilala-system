{{-- AI Insight button for the Generate and Saved tabs, where no report paper is rendered. --}}
@php
  $aiInsightFabData = [
    'fallback' => $previewInsight,
    'filters' => $filters,
    'url' => route('admin.harvests.reports.generate.insight'),
  ];
@endphp
<script type="application/json" id="ahr-ai-fab-data">@json($aiInsightFabData)</script>

<div id="ahr-ai-fab-root">
  <button type="button" class="ahr-ai-fab" id="ahr-ai-insight-open" aria-expanded="false" aria-controls="ahr-ai-insight-panel">
    <svg class="ahr-icon" aria-hidden="true"><use href="#ahr-i-sparkles"></use></svg>
    AI Insight
  </button>

  <aside class="ahr-ai-panel" id="ahr-ai-insight-panel" role="dialog" aria-modal="true" aria-hidden="true" inert aria-labelledby="ahr-ai-insight-title">
    <div class="ahr-ai-head">
      <div>
        <p class="ahr-ai-eyebrow">Quick overview</p>
        <h2 id="ahr-ai-insight-title">AI Insight</h2>
        <p class="ahr-ai-head-sub">A quick summary of the key points in this harvest report.</p>
      </div>
      <button type="button" class="ahr-ai-close" id="ahr-ai-insight-close" aria-label="Close AI insight">&times;</button>
    </div>
    <div class="ahr-ai-body" id="ahr-ai-insight-body" aria-live="polite"></div>
  </aside>
</div>

<script>
(function () {
  var root = document.getElementById('ahr-ai-fab-root');
  var dataNode = document.getElementById('ahr-ai-fab-data');
  if (!root || !dataNode) return;

  var config;
  try {
    config = JSON.parse(dataNode.textContent);
  } catch (error) {
    config = { fallback: { text: 'The report-based explanation is unavailable for this preview.', source_label: 'Report-based explanation' }, filters: {} };
  }

  var open = root.querySelector('#ahr-ai-insight-open');
  var panel = root.querySelector('#ahr-ai-insight-panel');
  var close = root.querySelector('#ahr-ai-insight-close');
  var body = root.querySelector('#ahr-ai-insight-body');
  var busy = false;
  var lastKey = '';
  var lastResult = null;

  function render(payload) {
    if (window.AhrAiInsight) {
      window.AhrAiInsight.render(body, payload);
      return;
    }

    body.textContent = payload.text || 'The guide is unavailable for this preview.';
  }

  function csrfToken() {
    var token = document.querySelector('meta[name="csrf-token"]');
    return token ? token.getAttribute('content') : '';
  }

  function requestInsight() {
    if (busy) return;

    var filterContext = window.__aqHarvestFilterCtx;
    var filters = filterContext ? filterContext.state : config.filters;
    var key = JSON.stringify(filters || {});
    if (lastResult && lastKey === key && lastResult.source === 'ai') {
      render(lastResult);
      return;
    }

    busy = true;
    if (window.AhrAiInsight) {
      window.AhrAiInsight.loading(body, 'Preparing a summary…');
    } else {
      body.textContent = 'Preparing a summary…';
    }

    fetch(config.url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': csrfToken()
      },
      body: JSON.stringify({ filters: filters || {}, language: 'en' })
    })
      .then(function (response) {
        if (!response.ok) throw new Error('Insight unavailable');
        return response.json();
      })
      .then(function (payload) {
        lastKey = key;
        lastResult = payload;
        render(payload);
      })
      .catch(function () {
        render(config.fallback);
      })
      .finally(function () { busy = false; });
  }

  function setOpen(state) {
    panel.classList.toggle('open', state);
    panel.setAttribute('aria-hidden', state ? 'false' : 'true');
    // aria-hidden alone leaves the close button inside the tab order; inert
    // takes the whole closed subtree out of the focus order (axe rule
    // aria-hidden-focus). Must be cleared before any focus() into the panel.
    panel.toggleAttribute('inert', !state);
    open.setAttribute('aria-expanded', state ? 'true' : 'false');
    if (state) requestInsight();
  }

  open.addEventListener('click', function () { setOpen(true); });
  close.addEventListener('click', function () { setOpen(false); });
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && panel.classList.contains('open')) setOpen(false);
  });
})();
</script>
