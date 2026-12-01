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

  <aside class="ahr-ai-panel" id="ahr-ai-insight-panel" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="ahr-ai-insight-title">
    <div class="ahr-ai-head">
      <div>
        <p class="ahr-ai-eyebrow">Plain-language guide</p>
        <h2 id="ahr-ai-insight-title">AI Insight</h2>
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
    body.innerHTML = '';

    String(payload.text || '')
      .split(/\r?\n/)
      .map(function (line) { return line.trim(); })
      .filter(function (line) { return line !== ''; })
      .forEach(function (line) {
        var paragraph = document.createElement('p');
        paragraph.className = 'ahr-ai-text';
        paragraph.textContent = line.replace(/^- /, '');
        body.appendChild(paragraph);
      });

    var meta = document.createElement('div');
    meta.className = 'ahr-ai-meta';
    var pill = document.createElement('span');
    pill.className = 'ahr-ai-pill';
    pill.textContent = payload.source_label || 'Report-based explanation';
    meta.appendChild(pill);
    if (payload.model) {
      var model = document.createElement('span');
      model.className = 'ahr-ai-pill';
      model.textContent = payload.model;
      meta.appendChild(model);
    }
    body.appendChild(meta);

    var note = document.createElement('p');
    note.className = 'ahr-ai-note';
    note.textContent = 'This guide uses only harvest records in the current selection. The generated report remains the official record.';
    body.appendChild(note);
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
    body.innerHTML = '<div class="ahr-ai-loading"><span class="ahr-generating-spinner"></span><span>Preparing explanation…</span></div>';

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
