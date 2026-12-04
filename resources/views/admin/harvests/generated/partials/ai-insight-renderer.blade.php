{{-- Shared card renderer for the harvest AI insight drawer. --}}
<script>
(function () {
  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }

  function icon(name, className) {
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'ahr-icon ' + (className || ''));
    svg.setAttribute('aria-hidden', 'true');
    var use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', '#ahr-i-' + (name || 'sparkles'));
    svg.appendChild(use);
    return svg;
  }

  function renderBars(chart) {
    var wrap = el('div', 'ahr-ai-bars');

    (chart.items || []).forEach(function (item) {
      var row = el('div', 'ahr-ai-bar');
      var head = el('div', 'ahr-ai-bar-head');
      head.appendChild(el('span', 'ahr-ai-bar-label', item.label || ''));
      head.appendChild(el('span', 'ahr-ai-bar-value', item.value || ''));
      row.appendChild(head);

      var track = el('div', 'ahr-ai-bar-track');
      var fill = el('div', 'ahr-ai-bar-fill');
      var pct = Math.max(0, Math.min(100, Number(item.pct) || 0));
      fill.setAttribute('data-bar-tone', item.tone || 'crop');
      fill.style.width = pct + '%';
      if (pct <= 0) fill.style.display = 'none';
      track.appendChild(fill);
      row.appendChild(track);
      wrap.appendChild(row);
    });

    return wrap;
  }

  function renderLegacy(container, payload) {
    String((payload && payload.text) || 'This guide is unavailable right now.')
      .split(/\r?\n/)
      .map(function (line) { return line.trim(); })
      .filter(function (line) { return line !== ''; })
      .forEach(function (line) {
        container.appendChild(el('p', 'ahr-ai-text', line.replace(/^- /, '')));
      });

    var meta = el('div', 'ahr-ai-meta');
    meta.appendChild(el('span', 'ahr-ai-pill', (payload && payload.source_label) || 'Guide from saved figures'));
    container.appendChild(meta);

    if (payload && payload.note) {
      container.appendChild(el('p', 'ahr-ai-note', payload.note));
    }
  }

  function render(container, payload) {
    if (!container) return;

    var content = payload && payload.content ? payload.content : payload;
    var hasCards = content
      && Array.isArray(content.sections) && content.sections.length > 0
      && Array.isArray(content.stats) && content.stats.length > 0;

    container.innerHTML = '';

    if (!hasCards) {
      renderLegacy(container, payload || {});
      return;
    }

    var intro = el('section', 'ahr-ai-intro');
    intro.appendChild(el('p', 'ahr-ai-kicker', payload.language === 'tl' ? 'Sa simpleng salita' : 'In simple words'));
    intro.appendChild(el('h3', 'ahr-ai-headline', content.headline || ''));
    intro.appendChild(el('p', 'ahr-ai-summary', content.summary || ''));
    container.appendChild(intro);

    var stats = el('div', 'ahr-ai-stats');
    content.stats.forEach(function (stat) {
      var card = el('div', 'ahr-ai-stat');
      var top = el('div', 'ahr-ai-stat-top');
      var iconWrap = el('span', 'ahr-ai-stat-icon');
      iconWrap.appendChild(icon(stat.icon || 'chart'));
      top.appendChild(iconWrap);
      top.appendChild(el('span', 'ahr-ai-stat-label', stat.label || ''));
      card.appendChild(top);
      card.appendChild(el('div', 'ahr-ai-stat-value', stat.value || ''));
      if (stat.hint) card.appendChild(el('div', 'ahr-ai-stat-hint', stat.hint));
      stats.appendChild(card);
    });
    container.appendChild(stats);

    var charts = {};
    (content.charts || []).forEach(function (chart) {
      if (chart && chart.key) charts[chart.key] = chart;
    });

    var sectionWrap = el('div', 'ahr-ai-sections');
    content.sections.forEach(function (section) {
      var card = el('section', 'ahr-ai-section');
      if (section.tone) card.setAttribute('data-tone', section.tone);

      var head = el('div', 'ahr-ai-section-head');
      var iconWrap = el('span', 'ahr-ai-section-icon');
      iconWrap.appendChild(icon(section.icon || 'sparkles'));
      head.appendChild(iconWrap);

      var heading = el('div', 'ahr-ai-section-heading');
      heading.appendChild(el('h4', 'ahr-ai-section-title', section.title || ''));
      if (section.highlight) heading.appendChild(el('span', 'ahr-ai-section-highlight', section.highlight));
      head.appendChild(heading);
      card.appendChild(head);
      card.appendChild(el('p', 'ahr-ai-section-text', section.text || ''));

      if (section.chart && charts[section.chart]) {
        card.appendChild(renderBars(charts[section.chart]));
      }

      sectionWrap.appendChild(card);
    });
    container.appendChild(sectionWrap);

    if (Array.isArray(content.takeaways) && content.takeaways.length > 0) {
      var remember = el('section', 'ahr-ai-remember');
      var rememberHead = el('div', 'ahr-ai-remember-head');
      rememberHead.appendChild(icon('bulb'));
      rememberHead.appendChild(document.createTextNode(payload.language === 'tl' ? 'Tandaan' : 'Remember'));
      remember.appendChild(rememberHead);

      var list = el('ul');
      content.takeaways.forEach(function (takeaway) {
        var item = el('li');
        item.appendChild(icon('check'));
        item.appendChild(el('span', null, takeaway));
        list.appendChild(item);
      });
      remember.appendChild(list);
      container.appendChild(remember);
    }

    if (content.question) {
      var question = el('div', 'ahr-ai-question');
      question.appendChild(icon('arrow'));
      question.appendChild(el('span', null, content.question));
      container.appendChild(question);
    }

    var meta = el('div', 'ahr-ai-meta');
    meta.appendChild(el('span', 'ahr-ai-pill', payload.source_label || 'Guide from saved figures'));
    if (payload.model) meta.appendChild(el('span', 'ahr-ai-pill', payload.model));
    container.appendChild(meta);

    if (content.note) container.appendChild(el('p', 'ahr-ai-note', content.note));
    if (content.glossary) container.appendChild(el('p', 'ahr-ai-glossary', content.glossary));
  }

  function loading(container, message) {
    if (!container) return;
    container.innerHTML = '';

    var wrap = el('div', 'ahr-ai-loading');
    wrap.appendChild(el('span', 'ahr-generating-spinner'));
    wrap.appendChild(el('span', 'ahr-ai-loading-copy', message || 'Preparing a simple guide…'));
    container.appendChild(wrap);

    var skeleton = el('div', 'ahr-ai-skeleton');
    for (var i = 0; i < 4; i++) skeleton.appendChild(el('span'));
    container.appendChild(skeleton);
  }

  function error(container, message) {
    if (!container) return;
    container.innerHTML = '';
    container.appendChild(el('p', 'ahr-ai-error', message || 'The guide could not be loaded right now. The saved report and its official figures are still available.'));
  }

  window.AhrAiInsight = {
    render: render,
    loading: loading,
    error: error
  };
})();
</script>
