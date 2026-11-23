/**
 * Open Peeps (CC0 — Pablo Stanley) minimal offline SVG character helper for HyperFrames 2D lessons.
 * Usage in HTML:
 *   <div class="peep" data-peep="presenter" data-accent="#1D4B3E" data-skin="#F3C6A5"></div>
 *   <script>window.OpenPeeps && window.OpenPeeps.mount();</script>
 */
(function (global) {
  'use strict';

  const BODIES = {
    presenter:
      '<path d="M55 215 C55 162, 145 162, 145 215 L155 265 L45 265 Z" fill="ACCENT" stroke="#1D1D1F" stroke-width="4" stroke-linejoin="round"/>' +
      '<path d="M142 184 Q172 166 184 146" fill="none" stroke="#1D1D1F" stroke-width="11" stroke-linecap="round"/>' +
      '<path d="M142 184 Q172 166 184 146" fill="none" stroke="ACCENT" stroke-width="5" stroke-linecap="round"/>' +
      '<circle cx="187" cy="142" r="8" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>',
    explaining:
      '<path d="M55 215 C55 162, 145 162, 145 215 L155 265 L45 265 Z" fill="ACCENT" stroke="#1D1D1F" stroke-width="4" stroke-linejoin="round"/>' +
      '<path d="M58 186 Q34 176 26 156" fill="none" stroke="#1D1D1F" stroke-width="10" stroke-linecap="round"/>' +
      '<path d="M142 186 Q166 176 174 156" fill="none" stroke="#1D1D1F" stroke-width="10" stroke-linecap="round"/>' +
      '<circle cx="24" cy="152" r="7.5" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>' +
      '<circle cx="176" cy="152" r="7.5" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>',
    thinking:
      '<path d="M55 215 C55 162, 145 162, 145 215 L155 265 L45 265 Z" fill="ACCENT" stroke="#1D1D1F" stroke-width="4" stroke-linejoin="round"/>' +
      '<path d="M138 190 Q146 164 118 148" fill="none" stroke="#1D1D1F" stroke-width="10" stroke-linecap="round"/>' +
      '<circle cx="115" cy="146" r="7.5" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>',
    celebrating:
      '<path d="M55 215 C55 162, 145 162, 145 215 L155 265 L45 265 Z" fill="ACCENT" stroke="#1D1D1F" stroke-width="4" stroke-linejoin="round"/>' +
      '<path d="M58 182 Q28 145 34 112" fill="none" stroke="#1D1D1F" stroke-width="10" stroke-linecap="round"/>' +
      '<path d="M142 182 Q172 145 166 112" fill="none" stroke="#1D1D1F" stroke-width="10" stroke-linecap="round"/>' +
      '<circle cx="34" cy="108" r="7.5" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>' +
      '<circle cx="166" cy="108" r="7.5" fill="SKIN" stroke="#1D1D1F" stroke-width="3.5"/>',
    standing:
      '<path d="M55 215 C55 162, 145 162, 145 215 L155 265 L45 265 Z" fill="ACCENT" stroke="#1D1D1F" stroke-width="4" stroke-linejoin="round"/>' +
      '<path d="M84 166 L100 186 L116 166" fill="#FFFFFF" stroke="#1D1D1F" stroke-width="3.5" stroke-linejoin="round"/>',
  };

  const HAIR = {
    short:
      '<path d="M64 96 C62 56, 138 56, 136 96 C128 76, 76 76, 64 96 Z" fill="#1D1D1F"/>',
    bun:
      '<circle cx="100" cy="48" r="16" fill="#1D1D1F"/>' +
      '<path d="M62 102 C60 56, 140 56, 138 102 C126 78, 74 78, 62 102 Z" fill="#1D1D1F"/>',
    curly:
      '<path d="M58 104 C50 84, 62 54, 100 52 C138 54, 150 84, 142 104 C132 82, 68 82, 58 104 Z" fill="#1D1D1F"/>',
    bob:
      '<path d="M56 128 C54 62, 146 62, 144 128 L134 124 C132 84, 68 84, 66 124 Z" fill="#1D1D1F"/>',
  };

  const FACES = {
    smile:
      '<circle cx="86" cy="106" r="4" fill="#1D1D1F"/><circle cx="114" cy="106" r="4" fill="#1D1D1F"/>' +
      '<path d="M88 122 Q100 134 112 122" fill="none" stroke="#1D1D1F" stroke-width="3.5" stroke-linecap="round"/>',
    open:
      '<circle cx="86" cy="106" r="4" fill="#1D1D1F"/><circle cx="114" cy="106" r="4" fill="#1D1D1F"/>' +
      '<path d="M87 121 Q100 138 113 121 Z" fill="#1D1D1F"/>',
    curious:
      '<circle cx="86" cy="106" r="4" fill="#1D1D1F"/><circle cx="114" cy="106" r="4" fill="#1D1D1F"/>' +
      '<path d="M78 96 Q86 91 93 95" fill="none" stroke="#1D1D1F" stroke-width="3" stroke-linecap="round"/>' +
      '<path d="M107 95 Q114 92 122 97" fill="none" stroke="#1D1D1F" stroke-width="3" stroke-linecap="round"/>' +
      '<path d="M92 124 Q100 120 108 124" fill="none" stroke="#1D1D1F" stroke-width="3.5" stroke-linecap="round"/>',
  };

  function svg(opts) {
    const o = opts || {};
    const body = (BODIES[o.pose] || BODIES.presenter)
      .replaceAll('ACCENT', o.accent || '#1D4B3E')
      .replaceAll('SKIN', o.skin || '#F3C6A5');
    const hair = HAIR[o.hair] || HAIR.short;
    const face = FACES[o.face] || (o.pose === 'thinking' ? FACES.curious : o.pose === 'celebrating' ? FACES.open : FACES.smile);
    const skin = o.skin || '#F3C6A5';
    const glasses = o.glasses
      ? '<rect x="74" y="98" width="22" height="16" rx="5" fill="none" stroke="#1D1D1F" stroke-width="3"/>' +
        '<rect x="104" y="98" width="22" height="16" rx="5" fill="none" stroke="#1D1D1F" stroke-width="3"/>' +
        '<line x1="96" y1="106" x2="104" y2="106" stroke="#1D1D1F" stroke-width="3"/>'
      : '';
    return (
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 265" width="100%" height="100%" aria-hidden="true">' +
      body +
      '<rect x="90" y="138" width="20" height="28" rx="8" fill="' + skin + '" stroke="#1D1D1F" stroke-width="3.5"/>' +
      '<circle cx="100" cy="108" r="36" fill="' + skin + '" stroke="#1D1D1F" stroke-width="4"/>' +
      hair +
      face +
      glasses +
      '</svg>'
    );
  }

  function mount(root) {
    const scope = root || document;
    scope.querySelectorAll('[data-peep]').forEach(function (el) {
      el.innerHTML = svg({
        pose: el.getAttribute('data-peep') || 'presenter',
        hair: el.getAttribute('data-hair') || 'short',
        face: el.getAttribute('data-face') || '',
        accent: el.getAttribute('data-accent') || '#1D4B3E',
        skin: el.getAttribute('data-skin') || '#F3C6A5',
        glasses: el.hasAttribute('data-glasses'),
      });
    });
  }

  global.OpenPeeps = { svg: svg, mount: mount, render: svg, createPeep: svg, random: svg };
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { mount(); });
    } else {
      mount();
    }
  }
})(typeof window !== 'undefined' ? window : globalThis);
