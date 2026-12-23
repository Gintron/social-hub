/*
 * A quote's card in motion: its words light up one after another while soft light drifts behind them, then the brand's
 * end card fades in. The page is the still card itself (templates/kinds/quote), so the type, the size and the safe zones
 * are the still card's. Nothing here runs on a clock: renderAt(t) paints exactly that moment, and
 * resources/js/catalog-frames.mjs takes a picture of it.
 */
(() => {
  const D = window.SCENE;
  const T = D.timeline;

  /** How bright a word is before its turn: the whole text can be read ahead from the first frame. */
  const DIM = 0.32;
  const WORD_FADE = 0.25;

  const clamp = (v) => Math.min(1, Math.max(0, v));
  const ease = (v) => 1 - (1 - clamp(v)) ** 3;

  const quote = document.querySelector('.quote');
  const text = quote.querySelector('.text');
  const rule = quote.querySelector('.rule');
  const source = quote.querySelector('.source');
  const accent = getComputedStyle(quote.querySelector('.mark')).color;

  // Every word in a span of its own. The spaces stay plain text, so the lines break where the still card's do.
  const words = [];
  const parts = text.textContent.split(/(\s+)/);
  text.textContent = '';

  for (const part of parts) {
    if (part === '') continue;

    if (/^\s+$/.test(part)) {
      text.append(part);
      continue;
    }

    const span = document.createElement('span');
    span.textContent = part;
    text.append(span);
    words.push(span);
  }

  // The first words are lit on the first frame: it is the one a viewer decides on.
  const lead = Math.min(2, words.length);
  const rest = words.length - lead;
  const startOf = (i) => (i < lead ? -WORD_FADE : ((i - lead) / Math.max(rest, 1)) * Math.max(T.lit - WORD_FADE, 0));

  // Light behind the words: two soft glows and some dust over the whole frame. The card takes over the quote's background
  // and everything on it goes see-through, so the light does not stop at the footer's edge.
  const card = document.querySelector('.card');
  card.style.background = getComputedStyle(quote).background;

  for (const child of card.children) {
    child.style.background = 'transparent';
    child.style.position = 'relative';
    child.style.zIndex = '1';
  }

  const layer = document.createElement('div');
  layer.style.cssText = 'position:absolute;inset:0;z-index:0;overflow:hidden';
  card.prepend(layer);

  const node = (css) => {
    const el = document.createElement('i');
    el.style.cssText = `position:absolute;display:block;border-radius:50%;${css}`;
    layer.append(el);

    return el;
  };

  const glows = [0, 1].map(() =>
    node(`width:1300px;height:1300px;left:-110px;top:-110px;opacity:.2;background:radial-gradient(closest-side, ${accent}, transparent)`),
  );

  // The same specks on every render: their places come from their number, not from chance.
  const noise = (n) => {
    const x = Math.sin(n * 127.1) * 43758.5453;

    return x - Math.floor(x);
  };

  const dust = Array.from({ length: 36 }, (_, n) => {
    const size = 4 + noise(n + 1) * 8;

    return {
      el: node(`width:${size}px;height:${size}px;background:${accent}`),
      x: noise(n + 2) * 1080,
      y: noise(n + 3) * 1920,
      speed: 35 + noise(n + 4) * 75,
      alpha: 0.18 + noise(n + 5) * 0.42,
      phase: noise(n + 6) * 6.28,
    };
  });

  let end = null;

  if (D.end) {
    end = new Image();
    end.src = D.end;
    end.style.cssText = 'position:fixed;left:0;top:0;width:1080px;height:1920px;opacity:0;z-index:10';
    document.body.append(end);
  }

  window.renderAt = (t) => {
    const lit = words.map((word, i) => clamp((t - startOf(i)) / WORD_FADE));
    // The word just reached is in the brand's accent until the next one is, so the eye has something to follow.
    const current = t < T.lit ? lit.reduce((last, v, i) => (v > 0 ? i : last), -1) : -1;

    words.forEach((word, i) => {
      word.style.opacity = String(DIM + (1 - DIM) * lit[i]);
      word.style.color = i === current ? accent : '';
    });

    text.style.transform = `scale(${1 + 0.035 * clamp(t / T.card)})`;

    const done = ease((t - T.lit + WORD_FADE) / 0.6);
    if (rule) rule.style.transform = `scaleX(${done})`;
    if (source) source.style.opacity = String(done);

    glows[0].style.transform = `translate(${-420 + 190 * Math.sin(t * 0.7)}px, ${-330 + 150 * Math.cos(t * 0.55)}px)`;
    glows[1].style.transform = `translate(${420 - 210 * Math.sin(t * 0.6)}px, ${650 - 170 * Math.cos(t * 0.8)}px)`;

    for (const speck of dust) {
      const y = (((speck.y - speck.speed * t) % 1920) + 1920) % 1920;
      speck.el.style.transform = `translate(${speck.x + 18 * Math.sin(t * 1.3 + speck.phase)}px, ${y}px)`;
      speck.el.style.opacity = String(speck.alpha);
    }

    if (end) {
      end.style.opacity = String(T.fade > 0 ? clamp((t - T.endAt) / T.fade) : Number(t >= T.endAt));
      // The same slow pull back the end card has in the slideshow.
      end.style.transform = `scale(${1.05 - 0.05 * clamp((t - T.endAt) / Math.max(T.duration - T.endAt, 0.001))})`;
    }

    return String(t);
  };

  window.sceneReady = Promise.all([document.fonts.ready, end ? end.decode() : null]).then(() => window.renderAt(0));
})();
