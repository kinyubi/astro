<?php
// ============================================================
// lightbox/index.php — compare and rate a DSO's images across sessions
// Route: /lightbox, /lightbox/<fragment>, /lightbox/<fragment>/<type>
//   (rewrite in public/.htaccess)
//
// Shows every session's _fav / _full / _wall / _4k image for one DSO side
// by side in a grid (walls are the _full turned to landscape on the fly,
// clockwise for _cw_, tagged "generated" -- unless MyWorks has a hand-made
// _wall, see lib.php), with 1–5 stars and a note per image (ImageRatings
// table). The DSO is picked with a titling.py-style fragment (andro, m31,
// wizard, ngc7380_mosaic). Data comes from api.php, pixels from img.php.
//
// The All tab (/lightbox/<fragment>/all) shows one image's Fav, Full and Wall
// side by side -- a pairing -- with arrows to step between the DSO's pairings.
//
// On the hosted site (no MyWorks), or with ?site=1, it shows the published
// copies in public/images instead -- see lib.php. The tag next to the title
// says which, and switches between the two when both are available.
// ============================================================

require_once __DIR__ . '/../admin/auth.php';

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$init = [
    'base' => $base,
    'q'    => (string)($_GET['q'] ?? ''),
    'type' => (string)($_GET['type'] ?? ''),
    'site' => !empty($_GET['site']) ? 1 : 0,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Lightbox</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  :root {
    --bg:      #0d1117;
    --surface: #161b22;
    --raised:  #1c2129;
    --border:  #30363d;
    --accent:  #58a6ff;
    --gold:    #e3b341;
    --danger:  #f85149;
    --ok:      #3fb950;
    --text:    #c9d1d9;
    --muted:   #c2c6cb;
    --radius:  6px;
    --tile:    300px;
  }
  html, body { background: var(--bg); color: var(--text); }
  body { font-family: 'Segoe UI', system-ui, sans-serif; font-size: 21px; min-height: 100vh; }
  button, input, select, textarea { font: inherit; color: inherit; }

  /* ── Top bar ─────────────────────────────────────────── */
  .bar {
    position: sticky; top: 0; z-index: 20;
    display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px;
    padding: 10px 18px; background: rgba(22,27,34,0.96);
    border-bottom: 1px solid var(--border); backdrop-filter: blur(6px);
  }
  .brand { color: var(--accent); font-weight: 600; font-size: 22px; text-decoration: none; white-space: nowrap; }
  .mode {
    font-size: 18px; color: var(--muted); text-decoration: none; white-space: nowrap;
    border: 1px solid var(--border); border-radius: 10px; padding: 2px 9px;
  }
  a.mode[href]:hover { border-color: var(--accent); color: var(--text); }
  .picker { display: flex; align-items: center; gap: 6px; }
  .navbtn {
    width: 44px; height: 48px; border-radius: var(--radius); cursor: pointer;
    background: var(--raised); border: 1px solid var(--border); font-size: 24px; line-height: 1;
  }
  .navbtn:hover { border-color: var(--accent); }
  .search { position: relative; }
  .search input {
    width: 400px; height: 48px; padding: 0 12px; border-radius: var(--radius);
    background: var(--bg); border: 1px solid var(--border); outline: none;
  }
  .search input:focus { border-color: var(--accent); }
  .suggest {
    position: absolute; top: 52px; left: 0; width: 600px; max-height: 60vh; overflow-y: auto;
    list-style: none; background: var(--surface); border: 1px solid var(--border);
    border-radius: var(--radius); box-shadow: 0 10px 30px rgba(0,0,0,0.5); display: none;
  }
  .suggest.open { display: block; }
  .suggest li {
    display: flex; justify-content: space-between; gap: 12px; align-items: baseline;
    padding: 7px 12px; cursor: pointer; border-bottom: 1px solid rgba(48,54,61,0.5);
  }
  .suggest li:last-child { border-bottom: 0; }
  .suggest li.active, .suggest li:hover { background: rgba(88,166,255,0.12); }
  .suggest .s-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .suggest .s-name small { color: var(--muted); margin-left: 6px; }
  .suggest .s-count { color: var(--muted); font-size: 18px; white-space: nowrap; }
  .suggest .s-count b { color: var(--text); font-weight: 600; }
  .suggest .pick { color: var(--accent); font-size: 16px; margin-left: 6px; }

  .types { display: flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; }
  .types button {
    padding: 7px 14px; background: var(--raised); border: 0; border-right: 1px solid var(--border);
    cursor: pointer; white-space: nowrap;
  }
  .types button:last-child { border-right: 0; }
  .types button .n { color: var(--muted); font-size: 18px; margin-left: 4px; }
  .types button.on { background: var(--accent); color: #000; font-weight: 600; }
  .types button.on .n { color: rgba(0,0,0,0.6); }
  .types button.empty:not(.on) { color: var(--muted); }

  .opts { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; color: var(--muted); font-size: 20px; }
  .opts label { display: flex; align-items: center; gap: 5px; cursor: pointer; white-space: nowrap; }
  .opts select {
    background: var(--raised); border: 1px solid var(--border); border-radius: var(--radius); padding: 4px 6px;
  }
  .opts input[type=range] { width: 110px; accent-color: var(--accent); }

  /* ── Heading ─────────────────────────────────────────── */
  .head { padding: 18px 18px 6px; display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 16px; }
  .head h1 { font-size: 33px; font-weight: 600; color: #e6edf3; }
  .head .sub { color: var(--muted); }
  .head .sub code { color: var(--text); background: var(--raised); padding: 1px 6px; border-radius: 4px; font-size: 18px; }
  .banner {
    margin: 8px 18px 0; padding: 8px 12px; border-radius: var(--radius); font-size: 20px;
    border: 1px solid rgba(210,153,34,0.6); background: rgba(210,153,34,0.1); color: #e3b341;
  }
  .missing { padding: 4px 18px 0; color: var(--muted); font-size: 20px; }
  /* MyWorks and the website / gallery out of step (local only) */
  .fix {
    margin: 8px 18px 0; padding: 10px 14px; border-radius: var(--radius); font-size: 18px;
    border: 1px solid rgba(88,166,255,0.5); background: rgba(88,166,255,0.08); color: var(--text);
  }
  .fix ul { margin: 6px 0 8px 22px; }
  .fix li { margin: 2px 0; }
  .fix code { background: var(--raised); padding: 1px 6px; border-radius: 4px; font-size: 16px; }
  .fix .fix-btn {
    background: var(--accent); color: #000; font-weight: 600; border: 0; border-radius: var(--radius);
    padding: 6px 14px; cursor: pointer;
  }
  .fix .fix-btn:disabled { opacity: 0.6; cursor: wait; }
  .fix .fix-note { color: var(--muted); font-size: 16px; margin-left: 10px; }
  .fix .fix-err { color: var(--danger); }
  .fix details { margin-top: 8px; }
  /* background publish + sync after a fav delete (bottom right) -- it says
     everything about the run itself, whatever image is on screen */
  .bgjob {
    position: fixed; right: 18px; bottom: 18px; z-index: 50; max-width: min(60vw, 900px);
    padding: 8px 14px; border-radius: var(--radius); font-size: 16px;
    border: 1px solid rgba(88,166,255,0.5); background: var(--raised); color: var(--text);
    box-shadow: 0 4px 16px rgba(0,0,0,0.5);
  }
  .bgjob.ok  { border-color: rgba(63,185,80,0.6); }
  .bgjob.bad { border-color: var(--danger); }
  .bgjob.bad .bghead { color: var(--danger); cursor: pointer; }
  .bgjob code { background: var(--bg); padding: 1px 6px; border-radius: 4px; font-size: 15px; }
  .bgjob .bgclose { margin-left: 10px; background: none; border: 0; color: var(--muted); font-size: 18px; cursor: pointer; }
  .bgjob .bgdetail div { color: var(--danger); margin-top: 6px; }
  .bgjob pre { white-space: pre-wrap; font-size: 14px; color: var(--muted); max-height: 45vh; overflow: auto; margin-top: 6px; }
  .fix pre { white-space: pre-wrap; font-size: 15px; color: var(--muted); max-height: 40vh; overflow: auto; margin-top: 6px; }
  .missing span { white-space: nowrap; }

  /* ── Grid ────────────────────────────────────────────── */
  .grid {
    display: grid; gap: 16px; padding: 14px 18px 40px;
    grid-template-columns: repeat(auto-fill, min(var(--tile), 100%));   /* tiles exactly the Size slider's width */
    align-items: start;
  }
  .tile {
    background: var(--surface); border: 1px solid var(--border); border-radius: 8px; overflow: hidden;
    transition: border-color 0.15s;
  }
  .tile:hover { border-color: #484f58; }
  .tile.top { border-color: var(--gold); box-shadow: 0 0 0 1px var(--gold); }
  .frame { background: #000; cursor: zoom-in; position: relative; }
  .frame img { display: block; width: 100%; height: 100%; object-fit: contain; }
  .frame .badge {
    position: absolute; top: 8px; left: 8px; background: var(--gold); color: #000;
    font-size: 16px; font-weight: 700; padding: 2px 7px; border-radius: 10px; display: none;
  }
  .tile.top .badge { display: block; }
  .meta { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 5px; }
  .row1 { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }
  .date { font-weight: 600; color: #e6edf3; margin-right: 2px; }
  .chip {
    font-size: 16px; padding: 1px 7px; border-radius: 10px; border: 1px solid var(--border); color: var(--muted);
  }
  .chip.rig  { color: var(--accent); border-color: rgba(88,166,255,0.4); }
  .chip.pal  { color: #d2a8ff; border-color: rgba(210,168,255,0.4); }
  .chip.site { color: var(--ok); border-color: rgba(63,185,80,0.4); }
  .chip.ign  { color: var(--danger); border-color: rgba(248,81,73,0.4); }
  .chip.hid  { color: #9da5ae; border-color: rgba(157,165,174,0.5); border-style: dashed; }
  /* hidden from the gallery: still shown, dimmed */
  .tile.hid .frame img { opacity: 0.45; }
  .tile.hid:hover .frame img { opacity: 0.8; }
  .chip.feat { color: var(--gold); border-color: rgba(227,179,65,0.5); }
  .chip.stale { color: #f0883e; border-color: rgba(240,136,62,0.55); }
  /* A fav generated from the _full (no _fav in MyWorks) */
  .tile.gen { border-style: dashed; border-color: rgba(240,136,62,0.6); }
  .chip.gen { color: #f0883e; border-color: rgba(240,136,62,0.55); }
  .frame .cmp {
    position: absolute; top: 8px; right: 8px; z-index: 2; font-size: 15px; cursor: pointer;
    background: rgba(13,17,23,0.85); border: 1px solid var(--border); border-radius: 10px;
    padding: 2px 9px; color: var(--muted);
  }
  .frame .cmp b { color: var(--text); font-weight: 600; }
  .frame .cmp:hover { border-color: var(--accent); }
  .delfav {
    align-self: flex-start; font-size: 15px; cursor: pointer; background: none;
    border: 1px solid rgba(248,81,73,0.5); color: var(--danger); border-radius: var(--radius); padding: 2px 10px;
  }
  .galbtn {
    align-self: flex-start; font-size: 15px; cursor: pointer; background: none;
    border: 1px solid var(--border); color: var(--muted); border-radius: var(--radius); padding: 2px 10px;
  }
  .galbtn:hover:not(:disabled) { border-color: var(--accent); color: var(--text); }
  .galbtn:disabled { opacity: 0.5; cursor: default; }
  .tilebtns { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .flash {
    position: fixed; left: 18px; bottom: 18px; z-index: 50; max-width: min(50vw, 700px);
    padding: 8px 14px; border-radius: var(--radius); font-size: 16px;
    border: 1px solid rgba(88,166,255,0.5); background: var(--raised); color: var(--text);
    box-shadow: 0 4px 16px rgba(0,0,0,0.5);
  }
  .flash.bad { border-color: var(--danger); color: var(--danger); }
  .delask { font-size: 15px; color: var(--danger); display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
  .delask button { font-size: 15px; cursor: pointer; border-radius: var(--radius); padding: 2px 12px; border: 1px solid var(--border); background: var(--raised); }
  .delask button[data-del-yes] { border-color: var(--danger); color: var(--danger); }
  /* All tab: the generated fav shown beside a real one (Compare) */
  .cmpcell { border: 1px dashed rgba(240,136,62,0.6); border-radius: 8px; overflow: hidden; background: var(--surface); }
  .cmpcell .frame { cursor: default; }
  .cmpcell .meta { padding: 10px 12px; }
  .row2 { color: var(--muted); font-size: 18px; }
  .file { color: #b0b5bb; font-size: 16px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

  .stars { display: flex; align-items: center; gap: 2px; }
  .stars button {
    background: none; border: 0; cursor: pointer; font-size: 30px; line-height: 1; color: #3d444d; padding: 0 1px;
  }
  .stars button.lit { color: var(--gold); }
  .stars:not(.ro) button:hover { transform: scale(1.15); }
  .stars.ro button { cursor: default; }
  .stars .st { margin-left: 8px; font-size: 16px; color: var(--muted); }
  .stars .st.err { color: var(--danger); }
  .note {
    width: 100%; min-height: 48px; resize: vertical; padding: 6px 8px; font-size: 20px;
    background: var(--bg); border: 1px solid var(--border); border-radius: var(--radius); outline: none;
  }
  .note:focus { border-color: var(--accent); }

  /* All tab: one pairing (fav + full + wall) at a time */
  .grid.pairmode { display: block; }
  .pnav { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; }
  .pwhere { color: var(--muted); font-size: 20px; }
  .pwhere b { color: #e6edf3; margin-right: 8px; }
  .pwhere code { color: var(--text); background: var(--raised); padding: 1px 6px; border-radius: 4px; font-size: 18px; }
  .pair { display: flex; gap: 16px; align-items: flex-start; }
  .pair > * { flex: 0 0 auto; }
  .ghost { border: 1px dashed var(--border); border-radius: 8px; overflow: hidden; }
  .ghost .frame { background: none; cursor: default; display: flex; align-items: center; justify-content: center; color: var(--muted); }
  .chip.kind { color: #e6edf3; }

  .empty { padding: 60px 18px; color: var(--muted); text-align: center; grid-column: 1 / -1; }
  .keys { padding: 0 18px 24px; color: #b0b5bb; font-size: 18px; }
  /* No pictures on screen (loading another DSO, nothing found, an error):
     hide the key help so it doesn't sit across the top of the page. */
  #grid:not(:has(.tile)) + .keys { display: none; }
  /* Off unless the top bar's "Keys" box is ticked (or ? is pressed). */
  body:not(.show-keys) .keys { display: none; }
  kbd {
    font-family: inherit; font-size: 16px; padding: 0 5px; border-radius: 4px;
    border: 1px solid var(--border); background: var(--raised); color: var(--text);
  }

  /* ── Viewer ──────────────────────────────────────────── */
  .viewer {
    position: fixed; inset: 0; z-index: 50; background: rgba(1,4,9,0.97);
    display: grid; grid-template-rows: auto 1fr auto;
  }
  .viewer[hidden] { display: none; }
  .v-top, .v-bot {
    display: flex; align-items: center; gap: 14px; padding: 10px 16px; flex-wrap: wrap;
    background: rgba(22,27,34,0.9);
  }
  .v-top { border-bottom: 1px solid var(--border); }
  .v-bot { border-top: 1px solid var(--border); }
  .v-title { font-weight: 600; color: #e6edf3; }
  .v-info { color: var(--muted); font-size: 20px; flex: 1; min-width: 200px; }
  .v-count { color: var(--muted); font-size: 20px; }
  .v-btn {
    background: var(--raised); border: 1px solid var(--border); border-radius: var(--radius);
    padding: 5px 11px; cursor: pointer; color: var(--text);
  }
  .v-btn:hover { border-color: var(--accent); }
  .v-stage { position: relative; overflow: hidden; min-height: 0; display: flex; align-items: center; justify-content: center; }
  .v-stage img { max-width: 100%; max-height: 100%; object-fit: contain; cursor: zoom-in; display: block; }
  .v-stage.zoom { overflow: auto; display: block; }
  .v-stage.zoom img { max-width: none; max-height: none; cursor: zoom-out; margin: auto; }
  .v-arrow {
    position: absolute; top: 50%; transform: translateY(-50%); z-index: 2;
    width: 60px; height: 96px; border-radius: var(--radius); border: 0; cursor: pointer;
    background: rgba(22,27,34,0.6); font-size: 39px; color: var(--text);
  }
  .v-arrow:hover { background: rgba(88,166,255,0.25); }
  .v-arrow.l { left: 10px; } .v-arrow.r { right: 10px; }
  .v-stage.zoom .v-arrow { position: fixed; top: 50%; }
  .v-bot .note { flex: 1; min-width: 240px; min-height: 48px; height: 48px; }
  .v-loading { position: absolute; top: 10px; right: 14px; font-size: 18px; color: var(--muted); }

  @media (max-width: 700px) {
    .search input { width: 260px; }
    .suggest { width: calc(100vw - 32px); }
  }
</style>
</head>
<body>

<header class="bar">
  <a class="brand" href="<?= htmlspecialchars($base) ?>/">🔭 Lightbox</a>
  <a class="mode" id="mode" hidden></a>
  <div class="picker">
    <button class="navbtn" id="prevDso" title="Previous DSO (←)">‹</button>
    <div class="search">
      <input id="q" type="text" autocomplete="off" spellcheck="false"
             placeholder="DSO fragment — andro, m31, wizard…">
      <ul class="suggest" id="suggest"></ul>
    </div>
    <button class="navbtn" id="nextDso" title="Next DSO (→)">›</button>
  </div>
  <nav class="types" id="types"></nav>
  <div class="opts">
    <label title="Include session folders marked IGNORE or bust (h). Images hidden from the gallery are always shown, dimmed."><input type="checkbox" id="optHid"> Show ignored sessions</label>
    <label title="Ticked: a star rating goes to the image's Fav, Full and Wall together. Unticked: only to the file you rate. Notes are always per file."><input type="checkbox" id="optTogether"> Rate Fav+Full+Wall together</label>
    <label title="Show the keyboard shortcuts below the pictures (?)"><input type="checkbox" id="optKeys"> Keys</label>
    <label>Sort
      <select id="optSort">
        <option value="date">Oldest first</option>
        <option value="date-desc">Newest first</option>
        <option value="rating">Rating</option>
        <option value="gallery">Gallery order</option>
      </select>
    </label>
    <label id="optSizeLabel" title="Tile width">Size <input type="range" id="optSize" min="160" max="900" step="10"></label>
  </div>
</header>

<section class="head">
  <h1 id="title">Loading…</h1>
  <div class="sub" id="sub"></div>
</section>
<div class="banner" id="banner" hidden></div>
<div class="fix" id="fix" hidden></div>
<div class="missing" id="missing"></div>
<main class="grid" id="grid"></main>
<div class="bgjob" id="bgjob" hidden></div>
<div class="flash" id="flash" hidden></div>
<div class="keys">
  <kbd>←</kbd> <kbd>→</kbd> DSO &nbsp; <kbd>↑</kbd> <kbd>↓</kbd> image type &nbsp; <kbd>/</kbd> search &nbsp;
  <kbd>h</kbd> show ignored sessions &nbsp;·&nbsp; All tab: <kbd>←</kbd> <kbd>→</kbd> image, <kbd>Shift</kbd>+arrow DSO &nbsp;·&nbsp; in the viewer:
  <kbd>←</kbd> <kbd>→</kbd> image &nbsp; <kbd>1</kbd>–<kbd>5</kbd> rate &nbsp; <kbd>0</kbd> clear &nbsp;
  <kbd>z</kbd> 100% &nbsp; <kbd>n</kbd> note &nbsp; <kbd>Esc</kbd> close &nbsp;·&nbsp; <kbd>?</kbd> hide these keys
</div>

<div class="viewer" id="viewer" hidden>
  <div class="v-top">
    <span class="v-title" id="vTitle"></span>
    <span class="v-info" id="vInfo"></span>
    <span class="v-count" id="vCount"></span>
    <button class="v-btn" id="vZoom" title="Toggle 100% (z)">100%</button>
    <a class="v-btn" id="vOpen" target="_blank" title="Open the original in a new tab" style="text-decoration:none">Original ↗</a>
    <button class="v-btn" id="vClose" title="Close (Esc)">✕</button>
  </div>
  <div class="v-stage" id="vStage">
    <button class="v-arrow l" id="vPrev" title="Previous (←)">‹</button>
    <img id="vImg" alt="">
    <button class="v-arrow r" id="vNext" title="Next (→)">›</button>
    <span class="v-loading" id="vLoading"></span>
  </div>
  <div class="v-bot">
    <div class="stars" id="vStars"></div>
    <textarea class="note" id="vNote" placeholder="Note…"></textarea>
  </div>
</div>

<script>
const INIT = <?= json_encode($init, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const BASE = INIT.base;
const SITE = INIT.site ? { site: 1 } : {};   // ?site=1: the published images, not MyWorks
const TYPES = ['fav', 'full', 'wall', '4k', 'all'];
const PAIR_TYPES = ['fav', 'full', 'wall'];   // what the All tab shows side by side
const TYPE_LABEL = { fav: 'Fav', full: 'Full', wall: 'Wall', '4k': '4K', all: 'All' };
const TYPE_RATIO = { fav: '4 / 5', full: '9 / 16', wall: '16 / 9', '4k': '16 / 9' };
const TYPE_TILE  = { fav: 300, full: 240, wall: 520, '4k': 520 };
const RATIOS = [[4,5],[1,1],[5,4],[9,16],[16,9],[3,4],[4,3],[2,3],[3,2]];

const $ = id => document.getElementById(id);
const store = {
  get(k, d) { try { const v = localStorage.getItem('lightbox.' + k); return v === null ? d : JSON.parse(v); } catch { return d; } },
  set(k, v) { try { localStorage.setItem('lightbox.' + k, JSON.stringify(v)); } catch {} },
};

const state = {
  dsos: [],          // server order (Python sorted()) — used for titling-style resolution
  nav: [],           // case-insensitive order — used for prev/next and the list
  folder: null,
  type: TYPES.includes(INIT.type) ? INIT.type : store.get('type', 'fav'),
  showHidden: store.get('showHidden', store.get('ignored', false)),
  sort: store.get('sort', 'date'),
  data: null,
  view: [],          // images in display order
  pairs: [],         // All tab: [{ key, session, base, date, fav, full, wall }]
  pIndex: 0,         // All tab: the pairing on screen
  vIndex: -1,
  zoom: false,
  reqId: 0,
  jobs: [],          // background publish + sync runs: { folder, sessions: Set, deleted: [], status }
  bgChain: Promise.resolve(),   // they run one at a time, in order
  bgFailed: [],      // [{ job, log }] runs that failed, shown in the box until dismissed
  bgDone: null,      // the run that just succeeded (the box shows it briefly)
};

// The All tab keeps its own sort setting, and starts in the gallery order set
// in DSO Admin; the other tabs share one, and start oldest first.
const sortKey = () => (state.type === 'all' ? 'sortAll' : 'sort');
function loadSort() {
  state.sort = store.get(sortKey(), state.type === 'all' ? 'gallery' : 'date');
  $('optSort').value = state.sort;
}
// Gallery order: images that aren't in the gallery (no order) go last, by date.
const galleryPos = x => (x.order === null || x.order === undefined ? 1e9 : x.order);

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

async function api(params, body) {
  const url = BASE + '/api.php?' + new URLSearchParams({ ...params, ...SITE });
  const opts = body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {};
  const r = await fetch(url, opts);
  const j = await r.json().catch(() => ({ error: 'Bad response (' + r.status + ')' }));
  if (!r.ok || j.error) throw new Error(j.error || ('HTTP ' + r.status));
  return j;
}

// gen: a real fav's generated counterpart (cut from its _full), for Compare
const imgUrl = (img, full, gen) => BASE + '/img.php?' + new URLSearchParams({
  p: state.data.project, s: img.session, f: img.file, ...(full ? { size: 'full' } : {}), ...(gen ? { gen: 1 } : {}),
  ...SITE, v: img.mtime || 0,
});
const canCompare = img => state.local && img.type === 'fav' && !img.generated && !!img.genSource;
const cmpLabel = img => img.showGen ? 'Real | <b>Generated</b>' : '<b>Real</b> | Generated';

// ── Formatting ─────────────────────────────────────────────
function fmtDate(iso) {
  if (!iso) return '';
  return new Date(iso + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
}
function fmtMinutes(m) {
  if (!m) return '';
  const h = Math.floor(m / 60), r = m % 60;
  return h ? `${h}h ${String(r).padStart(2, '0')}m` : `${r}m`;
}
function fmtBytes(b) {
  if (!b) return '';
  return b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.round(b / 1024) + ' KB';
}
function aspect(w, h) {
  if (!w || !h) return '';
  const r = w / h;
  for (const [a, b] of RATIOS) if (Math.abs(r / (a / b) - 1) <= 0.02) return `${w}×${h} ${a}:${b}`;
  return `${w}×${h} ${r.toFixed(2)}:1`;
}
function dsoLabel(d) { return d ? (d.name ? `${d.token} · ${d.name}` : d.folder) : ''; }

// ── titling.py-style resolution ────────────────────────────
function resolve(q) {
  q = q.trim().toLowerCase();
  if (!q) return { match: null, candidates: [] };
  const exact = state.dsos.find(d => d.folder.toLowerCase() === q);
  if (exact) return { match: exact.folder, candidates: [exact.folder] };
  const wantMosaic = q.includes('mosaic');
  const c = state.dsos.filter(d => {
    const l = d.folder.toLowerCase();
    return l.includes(q) && l.includes('mosaic') === wantMosaic;
  }).map(d => d.folder);
  return { match: c[0] || null, candidates: c };
}
const byFolder = f => state.dsos.find(d => d.folder === f);

// ── Suggestions ────────────────────────────────────────────
let sugItems = [], sugActive = -1;

function buildSuggest() {
  const q = $('q').value.trim().toLowerCase();
  const pick = resolve(q).match;
  let list;
  if (!q) {
    list = state.nav.slice();
  } else {
    // every word of the fragment must appear in the folder or common name ("wizard mosaic", "orion neb")
    const terms = q.split(/[\s_]+/).filter(Boolean);
    list = state.nav.filter(d => {
      const hay = (d.folder + ' ' + (d.name || '')).toLowerCase();
      return d.folder === pick || terms.every(t => hay.includes(t));
    });
    if (pick) list.sort((a, b) => (b.folder === pick) - (a.folder === pick));
  }
  sugItems = list;
  sugActive = list.length ? 0 : -1;
  const ul = $('suggest');
  ul.innerHTML = list.length ? list.map((d, i) => `
    <li data-i="${i}" class="${i === sugActive ? 'active' : ''}">
      <span class="s-name">${esc(d.folder)}${d.name ? `<small>${esc(d.name)}</small>` : ''}${d.folder === pick && q ? '<span class="pick">↵</span>' : ''}</span>
      <span class="s-count"><b>${d.counts[state.type]}</b> ${TYPE_LABEL[state.type]} · ${d.sessions} sess</span>
    </li>`).join('') : '<li style="cursor:default;color:var(--muted)">No DSO folder matches</li>';
  ul.classList.add('open');
}
function moveSuggest(delta) {
  if (!sugItems.length) return;
  sugActive = (sugActive + delta + sugItems.length) % sugItems.length;
  [...$('suggest').children].forEach((li, i) => li.classList.toggle('active', i === sugActive));
  $('suggest').children[sugActive].scrollIntoView({ block: 'nearest' });
}
function closeSuggest() { $('suggest').classList.remove('open'); }

$('q').addEventListener('focus', () => { $('q').select(); buildSuggest(); });
$('q').addEventListener('input', buildSuggest);
$('q').addEventListener('keydown', e => {
  if (e.key === 'ArrowDown') { e.preventDefault(); moveSuggest(1); }
  else if (e.key === 'ArrowUp') { e.preventDefault(); moveSuggest(-1); }
  else if (e.key === 'Escape') { closeSuggest(); $('q').value = dsoLabel(byFolder(state.folder)); $('q').blur(); }
  else if (e.key === 'Enter') {
    e.preventDefault();
    const d = sugItems[sugActive];
    if (d) { closeSuggest(); $('q').blur(); loadDso(d.folder); }
  }
});
$('suggest').addEventListener('mousedown', e => {
  const li = e.target.closest('li[data-i]');
  if (!li) return;
  e.preventDefault();
  closeSuggest(); $('q').blur();
  loadDso(sugItems[+li.dataset.i].folder);
});
$('q').addEventListener('blur', () => setTimeout(() => {
  closeSuggest();
  if (document.activeElement !== $('q')) $('q').value = dsoLabel(byFolder(state.folder));
}, 120));

// ── DSO / type switching ───────────────────────────────────
function stepDso(delta) {
  if (!state.nav.length) return;
  let i = state.nav.findIndex(d => d.folder === state.folder);
  for (let n = 0; n < state.nav.length; n++) {
    i = (i + delta + state.nav.length) % state.nav.length;
    if (state.nav[i].counts[state.type] > 0 || state.showHidden) return loadDso(state.nav[i].folder);
  }
}
function stepType(delta) {
  const i = TYPES.indexOf(state.type);
  setType(TYPES[(i + delta + TYPES.length) % TYPES.length]);
}
function setType(t) {
  if (t === state.type) return;
  state.type = t; store.set('type', t);
  loadSort();
  applyTileSize();
  load();
}
function loadDso(folder) {
  if (!folder) return;
  state.folder = folder;
  store.set('folder', folder);
  $('q').value = dsoLabel(byFolder(folder));
  load();
}

function renderTypes() {
  const d = byFolder(state.folder);
  $('types').innerHTML = TYPES.map(t => {
    const n = d ? d.counts[t] : 0;
    return `<button data-t="${t}" class="${t === state.type ? 'on' : ''} ${n ? '' : 'empty'}">${TYPE_LABEL[t]}<span class="n">${n}</span></button>`;
  }).join('');
}
$('types').addEventListener('click', e => { const b = e.target.closest('button'); if (b) setType(b.dataset.t); });
$('prevDso').addEventListener('click', () => stepDso(-1));
$('nextDso').addEventListener('click', () => stepDso(1));

// ── Options ────────────────────────────────────────────────
// The Size slider, remembered per tab. Fav/Full/Wall/4K: the width of each
// tile. All: the height of the pairing's three pictures (until you move it,
// as tall as fits the window; never wider than the page).
function applyTileSize() {
  const sizes = store.get('tile', {});
  const s = $('optSize');
  if (state.type === 'all') {
    s.min = 160; s.step = 10;
    $('optSizeLabel').title = 'Picture height';
    sizePair();                     // sets the slider's range and value
    return;
  }
  const px = sizes[state.type] || TYPE_TILE[state.type] || 300;
  s.min = 160; s.max = 900; s.step = 10;
  $('optSizeLabel').title = 'Tile width';
  document.documentElement.style.setProperty('--tile', px + 'px');
  s.value = px;
}
$('optSize').addEventListener('input', e => {
  const sizes = store.get('tile', {});
  sizes[state.type] = +e.target.value;
  store.set('tile', sizes);
  if (state.type === 'all') sizePair();
  else document.documentElement.style.setProperty('--tile', e.target.value + 'px');
});
$('optHid').checked = state.showHidden;
// Keyboard help under the pictures: off by default, remembered per browser.
function setShowKeys(on) {
  store.set('showKeys', on);
  $('optKeys').checked = on;
  document.body.classList.toggle('show-keys', on);
}
setShowKeys(store.get('showKeys', false));
$('optKeys').addEventListener('change', e => setShowKeys(e.target.checked));
// One rating for an image's Fav, Full and Wall (on by default), or per file.
state.together = store.get('rateTogether', true);
$('optTogether').checked = state.together;
$('optTogether').addEventListener('change', e => { state.together = e.target.checked; store.set('rateTogether', state.together); });
loadSort();
$('optHid').addEventListener('change', e => { state.showHidden = e.target.checked; store.set('showHidden', state.showHidden); load(); });
$('optSort').addEventListener('change', e => { state.sort = e.target.value; store.set(sortKey(), state.sort); render(); });

// ── Loading & rendering ────────────────────────────────────
async function load() {
  renderTypes();
  const id = ++state.reqId;
  history.replaceState(null, '', `${BASE}/${encodeURIComponent(state.folder)}/${state.type}${INIT.site ? '?site=1' : ''}`);
  const d = byFolder(state.folder);
  $('title').textContent = d ? (d.name ? `${d.token} — ${d.name}` : d.folder) : state.folder;
  document.title = `Lightbox · ${d ? d.token : state.folder} · ${TYPE_LABEL[state.type]}`;
  $('grid').innerHTML = '<div class="empty">Loading…</div>';
  state.inStep = null;          // another DSO (or a reload): its own check follows
  state.inStepLog = null;
  $('fix').hidden = true;
  try {
    const data = await api({ action: 'images', project: state.folder, type: state.type,
                             hidden: state.showHidden ? 1 : 0 });
    if (id !== state.reqId) return;
    state.data = data;
    render();
    checkInStep();
  } catch (err) {
    if (id !== state.reqId) return;
    state.data = null;
    $('grid').innerHTML = `<div class="empty">${esc(err.message)}</div>`;
    $('sub').textContent = ''; $('missing').textContent = '';
  }
}

// ── MyWorks vs website / gallery (local only) ──────────────
// Renders renamed or re-rendered in MyWorks that publish_images and the
// gallery sync haven't caught up with, and a button that runs both for
// this DSO (api.php action=fix).
let stepSeq = 0;
state.inStep = null;      // this DSO's last action=status answer
state.inStepLog = null;   // what "Publish and sync now" did, shown once

const imgKey = (session, name) => (session + '/' + name).toLowerCase();

// This DSO's out-of-step images, keyed by session/MyWorks name.
function inStepIndex() {
  const idx = new Map(), st = state.inStep;
  if (!st) return idx;
  for (const u of st.unpublished) idx.set(imgKey(u.session, u.base), { kind: u.webName ? 'renamed' : u.what, u });
  for (const u of st.unsynced) idx.set(imgKey(u.session, u.base), { kind: 'unsynced', u });
  return idx;
}

// Tag for a tile whose image is out of step ('' when it's fine).
function stepChip(img) {
  const e = inStepIndex().get(imgKey(img.session, img.name || img.base));
  if (!e || busySessions(state.folder).has(img.session.toLowerCase())) return '';
  const [label, tip] = ({
    renamed:  ['web name differs', `Renamed in MyWorks; the web image is still ${e.u.webName}`],
    missing:  ['not on web', 'No web image yet'],
    both:     ['not on web', 'No web image yet, or the MyWorks image is newer'],
    outdated: ['newer than web', 'The MyWorks image is newer than its web image'],
    unsynced: ['database entry stale', `The web image matches, but the database entry still points to ${e.u.entryName}, which is no longer on the web`],
  })[e.kind] || ['out of step', ''];
  return `<span class="chip stale" title="${esc(tip)}">${label}</span>`;
}

async function checkInStep(log) {
  const box = $('fix');
  const seq = ++stepSeq;              // only the latest check gets to draw
  if (!state.local || !state.folder) { state.inStep = null; box.hidden = true; return; }
  const folder = state.folder;
  let st;
  try { st = await api({ action: 'status', project: folder }); }
  catch { if (seq === stepSeq) { state.inStep = null; box.hidden = true; } return; }
  if (seq !== stepSeq || folder !== state.folder) return;
  state.inStep = st;
  state.inStepLog = log || null;
  if (st.unpublished.length || st.unsynced.length) render();   // redraw so the tiles get their tags
  else renderInStep();
}

// The notice under the heading. It only talks about the images on screen:
// the pairing in the All tab, the tiles on the other tabs.
function renderInStep() {
  const box = $('fix');
  const st = state.inStep || { unpublished: [], unsynced: [], duplicates: [], canFix: false };
  const log = state.inStepLog;
  if (!state.data) { box.hidden = true; return; }
  const busy = busySessions(state.folder);   // being published in the background: not out of step
  const pair = state.data.type === 'all' ? state.pairs[state.pIndex] : null;
  const onScreen = new Set(state.data.type === 'all'
    ? (pair ? [imgKey(pair.session, pair.name)] : [])
    : state.view.map(i => imgKey(i.session, i.name || i.base)));
  const shown = u => onScreen.has(imgKey(u.session, u.base)) && !busy.has(u.session.toLowerCase());
  const names = new Set([...onScreen].map(k => k.slice(k.indexOf('/') + 1)));
  const items = [];
  const sessions = new Set();         // what the button publishes
  const mine = u => `MyWorks image <code>${esc(u.base)}</code> <small>(${esc(u.session)})</small>`;
  for (const u of st.unpublished.filter(shown)) {
    sessions.add(u.session);
    if (u.webName) {
      items.push(`${mine(u)}: renamed in MyWorks -- the web image is still <code>${esc(u.webName)}</code>`);
    } else {
      items.push(`${mine(u)}: ${u.what === 'outdated' ? 'newer than its web image' : 'no web image yet'}`);
    }
  }
  for (const u of st.unsynced.filter(shown)) {
    sessions.add(u.session);
    items.push(`${mine(u)}: its web image matches, but the database entry still points to <code>${esc(u.entryName)}</code>, which is no longer on the web`);
  }
  const dups = st.duplicates.filter(d => names.has(d.File.replace(/_(fav|full)\.jpe?g$/i, ''))).map(d => `<code>${esc(d.File)}</code> is in more than one session (${d.Sessions.map(esc).join(', ')}), so it can't be published -- rename one`);
  if (!items.length && !dups.length && !log) { box.hidden = true; return; }

  const d = byFolder(state.folder);
  let html = '';
  if (items.length) {
    const cmds = [...sessions].map(s => `publish_images "${state.folder}\\${s}" -a`);
    html += `<b>${items.length === 1 ? 'This MyWorks image is' : items.length + ' of these MyWorks images are'} out of step with the web:</b><ul>${items.map(i => `<li>${i}</li>`).join('')}</ul>`;
    html += st.canFix
      ? `<button class="fix-btn" id="fixBtn">Publish and sync now</button><span class="fix-note">runs ${cmds.map(esc).join(', ')}, then syncs the database entries for ${esc(d ? d.token : state.folder)}</span>`
      : `<span class="fix-note">Run ${cmds.map(esc).join(', ')}, then sync_gallery.cmd ${esc(d ? d.token : state.folder)} -a.</span>`;
    state.fixSessions = [...sessions];
  } else if (log) {
    html += log.ok ? '<b>✓ The web images and the database entries are in step with MyWorks.</b>' : '';
  }
  if (dups.length) html += `<ul>${dups.map(x => `<li>${x}</li>`).join('')}</ul>`;
  if (log) {
    if (log.error) html += `<div class="fix-err">${esc(log.error)}</div>`;
    if (log.syncError) html += `<div class="fix-err">${esc(log.syncError)}</div>`;
    const text = [log.publish ? 'publish_images:\n' + log.publish : '',
                  log.sync && log.sync.length ? 'Database sync:\n' + log.sync.join('\n') : ''].filter(Boolean).join('\n\n');
    if (text) html += `<details${log.ok ? '' : ' open'}><summary>What was done</summary><pre>${esc(text)}</pre></details>`;
  }
  box.innerHTML = html;
  box.hidden = false;
  const btn = $('fixBtn');
  if (btn) btn.addEventListener('click', fixInStep);
}

async function fixInStep() {
  const btn = $('fixBtn');
  const folder = state.folder;
  btn.disabled = true;
  if (state.jobs.length) {            // never two publish_images runs at once
    btn.textContent = 'Waiting for the background publish…';
    await state.bgChain;
  }
  btn.textContent = 'Publishing and syncing…';
  let log;
  try { log = await api({ action: 'fix' }, { project: folder, sessions: state.fixSessions || [] }); }
  catch (err) { log = { ok: false, error: err.message }; }
  if (folder !== state.folder) return;
  // Reload the DSO list (counts) and this DSO's images, then show what was done
  // (checkInStep(log) is the latest check, so it wins over the one load() starts).
  try { state.dsos = (await api({ action: 'dsos' })).dsos; } catch {}
  await load();
  checkInStep(log);
}

function sortedImages() {
  const imgs = state.data.images.slice();
  const byDate = (a, b) => (a.session < b.session ? -1 : a.session > b.session ? 1 : a.file.localeCompare(b.file));
  if (state.sort === 'date-desc') imgs.sort((a, b) => -byDate(a, b));
  else if (state.sort === 'rating') imgs.sort((a, b) => (b.rating || 0) - (a.rating || 0) || byDate(a, b));
  else if (state.sort === 'gallery') imgs.sort((a, b) => galleryPos(a) - galleryPos(b) || byDate(a, b));
  else imgs.sort(byDate);
  return imgs;
}

function render() {
  const data = state.data;
  if (!data) return;
  const ro = !!data.ratingsError;
  $('banner').hidden = !ro;
  $('banner').textContent = data.ratingsError || '';

  const withImg = data.sessions.filter(s => s.count > 0).length;
  const all = data.type === 'all';
  const suffix = all ? 'images' : `_${data.type}`;
  $('sub').innerHTML = `<code>${esc(data.project)}</code> &nbsp; ${data.sessions.length} session${data.sessions.length === 1 ? '' : 's'}, ${withImg} with ${all ? '' : 'a '}${esc(suffix)}`;
  const missing = data.sessions.filter(s => s.count === 0);
  $('missing').innerHTML = missing.length
    ? 'No ' + esc(suffix) + ' in: ' + missing.map(s => `<span>${esc(s.session)}${s.ignored ? ' (ignored)' : ''}</span>`).join(', ')
    : '';

  $('grid').classList.toggle('pairmode', all);
  if (all) buildPairs(); else state.view = sortedImages();
  const best = bestRating();
  if (!state.view.length) {
    $('grid').innerHTML = `<div class="empty">No ${all ? '' : esc(suffix) + ' '}images for this DSO.</div>`;
    renderInStep();
    return;
  }
  if (all) { renderPair(); return; }
  $('grid').innerHTML = state.view.map((img, i) => tileHtml(img, i, best, `aspect-ratio:${TYPE_RATIO[data.type]}`)).join('');
  renderInStep();
}

// Best rating on the page (its tiles get the gold border). Not used in the
// All tab, where a Fav, a Full and a Wall aren't competing.
function bestRating() {
  return state.data.type === 'all' ? 0 : Math.max(0, ...state.view.map(i => i.rating || 0));
}

// ── All tab: pairings ──────────────────────────────────────
// A pairing is one image's Fav, Full and Wall: same session, same base name.
function buildPairs() {
  const keep = state.pairs[state.pIndex] ? state.pairs[state.pIndex].key : null;
  const map = new Map();
  for (const img of state.data.images) {
    const key = img.session + '/' + img.base;
    if (!map.has(key)) map.set(key, { key, session: img.session, base: img.base, name: img.name || img.base, date: img.date, order: img.order });
    map.get(key)[img.type] = img;
  }
  const pairs = [...map.values()];
  const rating = p => Math.max(0, ...PAIR_TYPES.map(t => (p[t] && p[t].rating) || 0));
  const byDate = (a, b) => (a.key < b.key ? -1 : a.key > b.key ? 1 : 0);
  if (state.sort === 'date-desc') pairs.sort((a, b) => -byDate(a, b));
  else if (state.sort === 'rating') pairs.sort((a, b) => rating(b) - rating(a) || byDate(a, b));
  else if (state.sort === 'gallery') pairs.sort((a, b) => galleryPos(a) - galleryPos(b) || byDate(a, b));
  else pairs.sort(byDate);
  state.pairs = pairs;
  // the viewer steps through this: each pairing's three, then the next pairing
  state.view = pairs.flatMap(p => PAIR_TYPES.map(t => p[t]).filter(Boolean));
  state.pIndex = Math.max(0, pairs.findIndex(p => p.key === keep));
}

// width / height of a pairing's slot: the image's own, or the type's usual shape if it's missing
function pairRatio(p, t) {
  const img = p[t];
  if (img && img.width && img.height) return img.width / img.height;
  const [w, h] = TYPE_RATIO[t].split('/').map(Number);
  return w / h;
}

function renderPair() {
  const p = state.pairs[state.pIndex];
  const n = state.pairs.length;
  const btn = (d, ch, tip) => n > 1 ? `<button class="navbtn" data-pstep="${d}" title="${tip}">${ch}</button>` : '';
  // Compare: the fav generated from the _full, next to the real one
  const cmp = p.fav && canCompare(p.fav);
  const showCmp = cmp && state.pairCompare;
  const cells = [], ratios = [];
  for (const t of PAIR_TYPES) {
    ratios.push(pairRatio(p, t));
    cells.push(p[t]
      ? tileHtml(p[t], state.view.indexOf(p[t]), 0, `aspect-ratio:${pairRatio(p, t)}`)
      : `<div class="ghost"><div class="frame" style="aspect-ratio:${pairRatio(p, t)}">no _${t}</div></div>`);
    if (t === 'fav' && showCmp) {
      const r = p.fav.genWidth && p.fav.genHeight ? p.fav.genWidth / p.fav.genHeight : 0.8;
      ratios.push(r);
      cells.push(`<div class="cmpcell"><div class="frame" style="aspect-ratio:${r}"><img src="${esc(imgUrl(p.fav, false, true))}" alt=""></div>
        <div class="meta"><span class="chip gen" title="What publish_images would make from the _full if there were no _fav: 4:5, equal amounts off the top and bottom">generated fav, for comparison</span></div></div>`);
    }
  }
  state.pairRatios = ratios;
  $('grid').innerHTML = `
    <div class="pnav">
      ${btn(-1, '‹', 'Previous image (←)')}
      <span class="pwhere"><b>${state.pIndex + 1} / ${n}</b> ${esc(fmtDate(p.date))} &nbsp; <code>${esc(p.session)}</code> &nbsp; ${esc(p.name)}</span>
      ${btn(1, '›', 'Next image (→)')}
      ${cmp ? `<button class="v-btn" data-pcmp>${showCmp ? 'Hide the generated fav' : 'Compare with generated fav'}</button>` : ''}
      ${galleryBtn(PAIR_TYPES.map(t => p[t]).find(Boolean))}
    </div>
    <div class="pair">${cells.join('')}</div>`;
  sizePair();
  renderInStep();               // the notice follows the pairing on screen
}

// Give the three the same picture height, as tall as fits the window and the page width.
function sizePair() {
  if (!state.data || state.data.type !== 'all' || !state.pairs.length) return;
  const p = state.pairs[state.pIndex];
  const ratios = state.pairRatios || PAIR_TYPES.map(t => pairRatio(p, t));
  const availW = $('grid').clientWidth - 36 - 16 * (ratios.length - 1) - 2 * ratios.length;   // padding, gaps, borders
  const availH = Math.max(240, window.innerHeight - 470);  // top bar, heading, arrows, stars and note
  const maxH = Math.max(160, Math.floor(availW / ratios.reduce((a, b) => a + b, 0)));   // as wide as the page
  const chosen = store.get('tile', {}).all;                // the Size slider, once moved
  const h = Math.min(maxH, chosen || availH);
  const s = $('optSize');
  s.max = maxH;
  s.value = Math.round(h);
  [...$('grid').querySelectorAll('.pair > *')].forEach((el, k) => { el.style.width = Math.floor(h * ratios[k]) + 'px'; });
}
window.addEventListener('resize', sizePair);

function stepPair(delta) {
  const n = state.pairs.length;
  if (n < 2) return;
  state.pIndex = (state.pIndex + delta + n) % n;
  renderPair();
}

function tileHtml(img, i, best, frameStyle) {
  const data = state.data, ro = !!data.ratingsError;
  return `
    <article class="tile ${best && img.rating === best ? 'top' : ''} ${img.generated ? 'gen' : ''} ${img.hidden ? 'hid' : ''}" data-i="${i}">
      <div class="frame" style="${frameStyle}">
        <span class="badge">★ Best</span>
        ${canCompare(img) && data.type !== 'all' ? `<button class="cmp" data-cmp title="Switch between this _fav and the fav publish_images would make from the _full">${cmpLabel(img)}</button>` : ''}
        <img loading="lazy" src="${esc(imgUrl(img, false, img.showGen))}" alt="${esc(img.file)}">
      </div>
      <div class="meta">
        <div class="row1">
          ${data.type === 'all' ? `<span class="chip kind">${TYPE_LABEL[img.type]}</span>` : ''}
          <span class="date">${esc(fmtDate(img.date))}</span>
          ${img.featured ? `<span class="chip feat" title="The featured image in the gallery (set in DSO Admin)">featured</span>` : ''}
          ${img.generated ? `<span class="chip gen" title="${img.type === 'wall'
            ? 'No _wall in MyWorks: made from the _full, turned to landscape by the _cw_ / _fw_ rule. Put a hand-made _wall in the session folder when the rule gets it wrong.'
            : 'No _fav in MyWorks: cut from the _full, 4:5 with equal amounts off the top and bottom -- what the gallery shows and downloads'}">generated</span>` : ''}
          ${stepChip(img)}
          ${img.rig ? `<span class="chip rig">${esc(img.rig)}</span>` : ''}
          ${img.mosaic ? `<span class="chip">mosaic</span>` : ''}
          ${img.palette ? `<span class="chip pal">${esc(img.palette)}</span>` : ''}
          ${img.rotate ? `<span class="chip" title="Made from the _full, turned ${img.rotate > 0 ? 'clockwise (_cw_)' : 'counterclockwise'}${img.flip ? ' and flipped (_fw_)' : ''}">${img.rotate > 0 ? '↻ CW' : '↺ CCW'}${img.flip ? ' ⇋' : ''}</span>` : ''}
          ${img.onSite && !state.hosted ? `<span class="chip site" title="${data.type === 'wall' ? 'Its _full is' : 'Same file name is'} in public/images">on site</span>` : ''}
          ${img.ignored ? `<span class="chip ign">ignored</span>` : ''}
          ${img.hidden ? `<span class="chip hid" title="Not shown in the public gallery (hidden here or in DSO Admin). Its Fav, Full and Wall are one gallery image.">hidden from gallery</span>` : ''}
        </div>
        <div class="row2">${[
          img.frames ? `${img.frames} × ${img.exposure}s` : '',
          fmtMinutes(img.minutes), aspect(img.width, img.height), fmtBytes(img.bytes),
        ].filter(Boolean).map(esc).join(' · ')}</div>
        <div class="file" title="${esc(img.session + '\\' + (img.source || img.file))}">${img.generated ? 'made from ' : ''}${esc(img.source || img.file)}</div>
        <div class="tilebtns">
          ${data.type !== 'all' ? galleryBtn(img) : ''}
          ${state.local && img.type === 'fav' && !img.generated ? `<button class="delfav" data-del title="Delete this _fav from MyWorks; the fav generated from the _full takes its place">Delete fav</button>` : ''}
        </div>
        ${starsHtml(img.rating, ro)}
        <textarea class="note" rows="1" placeholder="Note…" ${ro ? 'readonly' : ''}>${esc(img.note)}</textarea>
      </div>
    </article>`;
}

// Hide from / show in the public gallery. It acts on the database entry, so
// the image's Fav, Full and Wall change together. The All tab has one for
// the pairing (in the arrows bar), the other tabs one per tile.
function galleryBtn(img) {
  if (!img) return '';
  if (!img.entryId) {
    return `<button class="galbtn" disabled title="No database entry yet -- publish it (and sync) first">Hide from gallery</button>`;
  }
  return img.hidden
    ? `<button class="galbtn" data-gal="show" data-gid="${img.entryId}" title="Show it in the public gallery again (at the end of the DSO's images)">Show in gallery</button>`
    : `<button class="galbtn" data-gal="hide" data-gid="${img.entryId}" title="Leave it out of the public gallery. It stays in MyWorks, on the web and here (dimmed); its caption and settings are kept.">Hide from gallery</button>`;
}

const ADMIN = BASE.replace(/\/lightbox$/, '') + '/admin';

async function setGalleryHidden(gid, hide, btn) {
  if (btn) { btn.disabled = true; btn.textContent = hide ? 'Hiding…' : 'Showing…'; }
  const project = state.data.project;
  let r;
  try {
    const res = await fetch(ADMIN + '/api_gallery_image.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ GalleryImageID: gid, action: hide ? 'hide' : 'unhide' }),
    });
    r = await res.json().catch(() => ({ error: 'Bad response (' + res.status + ')' }));
    if (!res.ok || r.error) throw new Error(r.error || ('HTTP ' + res.status));
  } catch (err) {
    flash(`Couldn't ${hide ? 'hide' : 'show'} it: ${esc(err.message)}`, true);
    if (state.data && state.data.project === project) render();
    return;
  }
  if (!state.data || state.data.project !== project) return;
  // The DSO's entries as they are now: hidden, featured and gallery order.
  const rows = new Map(r.images.map((x, k) => [x.GalleryImageID, { ...x, pos: k }]));
  for (const img of state.data.images) {
    const x = rows.get(img.entryId);
    if (!x) continue;
    img.hidden = !!x.IsHidden;
    img.featured = !!x.IsFeature;
    img.order = x.pos;
  }
  render();
  refreshViewerMeta();
  const name = (state.data.images.find(i => i.entryId === gid) || {}).name || '';
  flash(`${hide ? 'Hidden from' : 'Shown in'} the gallery: <code>${esc(name)}</code>`
        + (r.promoted ? ` -- <code>${esc(r.promoted)}</code> is now the featured image` : ''));
}

function flash(html, bad) {
  const el = $('flash');
  clearTimeout(state.flashTimer);
  el.className = 'flash' + (bad ? ' bad' : '');
  el.innerHTML = html;
  el.hidden = false;
  state.flashTimer = setTimeout(() => { el.hidden = true; }, bad ? 10000 : 6000);
}
$('flash').addEventListener('click', () => { $('flash').hidden = true; });

function starsHtml(rating, ro) {
  let h = `<div class="stars ${ro ? 'ro' : ''}">`;
  for (let n = 1; n <= 5; n++) h += `<button data-n="${n}" class="${rating >= n ? 'lit' : ''}" title="${n} star${n > 1 ? 's' : ''}" tabindex="-1">★</button>`;
  return h + '<span class="st"></span></div>';
}

// ── Saving ratings & notes ─────────────────────────────────
const noteTimers = new Map();

// together: the rating also goes to the image's other Fav / Full / Wall
// (only when the "Rate Fav+Full+Wall together" box is ticked, and only
// for a rating -- a note is always just this file's).
async function save(img, statusEl, together = false) {
  if (state.data.ratingsError) return;
  together = together && state.together && PAIR_TYPES.includes(img.type);
  const body = { project: state.data.project, session: img.session, file: img.file, rating: img.rating ?? null,
                 note: img.note || '', together };
  if (statusEl) { statusEl.className = 'st'; statusEl.textContent = 'saving…'; }
  try {
    const res = await api({ action: 'rate' }, body);
    if (together && res.files) {
      // the other files of the image on this page take the same rating
      const rated = new Set(res.files.map(f => f.toLowerCase()));
      for (const o of state.data.images) {
        if (o !== img && o.session === img.session && rated.has(o.file.toLowerCase())) o.rating = img.rating ?? null;
      }
      refreshTile();
      refreshViewerMeta();
    }
    if (statusEl) { statusEl.textContent = 'saved'; setTimeout(() => { if (statusEl.textContent === 'saved') statusEl.textContent = ''; }, 1500); }
  } catch (err) {
    if (statusEl) { statusEl.className = 'st err'; statusEl.textContent = err.message; }
  }
}

function setRating(img, n) {
  img.rating = img.rating === n ? null : n;
  const i = state.view.indexOf(img);
  refreshTile(i);
  refreshViewerMeta();
  const tile = $('grid').querySelector(`.tile[data-i="${i}"]`);
  save(img, (state.vIndex === i && !$('viewer').hidden) ? $('vStars').querySelector('.st') : tile?.querySelector('.st'), true);
}

function setNote(img, text, statusEl) {
  img.note = text;
  clearTimeout(noteTimers.get(img));
  noteTimers.set(img, setTimeout(() => save(img, statusEl), 700));
}

function refreshTile(i) {
  const best = bestRating();
  $('grid').querySelectorAll('.tile').forEach(t => {
    const img = state.view[+t.dataset.i];
    t.classList.toggle('top', !!best && img.rating === best);
    t.querySelectorAll('.stars button').forEach(b => b.classList.toggle('lit', (img.rating || 0) >= +b.dataset.n));
    const ta = t.querySelector('.note');
    if (document.activeElement !== ta && ta.value !== (img.note || '')) ta.value = img.note || '';
  });
}

$('grid').addEventListener('click', e => {
  const ps = e.target.closest('[data-pstep]');
  if (ps) { stepPair(+ps.dataset.pstep); return; }
  if (e.target.closest('[data-pcmp]')) { state.pairCompare = !state.pairCompare; renderPair(); return; }
  const gal = e.target.closest('[data-gal]');
  if (gal) { setGalleryHidden(+gal.dataset.gid, gal.dataset.gal === 'hide', gal); return; }
  const tile = e.target.closest('.tile');
  if (!tile) return;
  const img = state.view[+tile.dataset.i];
  if (e.target.closest('[data-cmp]')) {            // Fav tab: real <-> generated in the same frame
    img.showGen = !img.showGen;
    tile.querySelector('.frame img').src = imgUrl(img, false, img.showGen);
    tile.querySelector('[data-cmp]').innerHTML = cmpLabel(img);
    return;
  }
  if (e.target.closest('[data-del]')) { askDeleteFav(tile, img); return; }
  if (e.target.closest('[data-del-no]')) { render(); return; }
  if (e.target.closest('[data-del-yes]')) { deleteFav(tile, img); return; }
  const star = e.target.closest('.stars button');
  if (star) { if (!state.data.ratingsError) setRating(img, +star.dataset.n); return; }
  if (e.target.closest('.frame')) openViewer(+tile.dataset.i);
});
$('grid').addEventListener('input', e => {
  if (!e.target.classList.contains('note')) return;
  const tile = e.target.closest('.tile');
  setNote(state.view[+tile.dataset.i], e.target.value, tile.querySelector('.st'));
});

// ── Deleting a fav (local only) ────────────────────────────
function askDeleteFav(tile, img) {
  const b = tile.querySelector('[data-del]');
  const ask = document.createElement('div');
  ask.className = 'delask';
  ask.innerHTML = `Delete <code>${esc(img.file)}</code> from MyWorks? <button data-del-yes>Yes</button><button data-del-no>No</button>`;
  b.replaceWith(ask);
}

// Deletes the _fav (api.php action=deletefav, quick); the image comes back at
// once as its generated fav. Publishing the session and syncing the database
// entries then runs in the background (queueFix), so you can carry on.
async function deleteFav(tile, img) {
  const ask = tile.querySelector('.delask');
  if (ask) ask.textContent = 'Deleting…';
  const folder = state.folder;
  let r;
  try { r = await api({ action: 'deletefav' }, { project: folder, session: img.session, file: img.file }); }
  catch (err) {
    if (ask) ask.innerHTML = `<span style="color:var(--danger)">${esc(err.message)}</span> <button data-del-no>OK</button>`;
    return;
  }
  // An ignored session has nothing on the website, so there's nothing to publish.
  if (!img.ignored) queueFix(folder, img.session, r.deleted);
  if (folder === state.folder) await load();
}

// ── Background publish + sync ──────────────────────────────
// One publish_images run at a time. Deletes made while a run is waiting its
// turn join it, so several deletes in one DSO publish once. A run that has
// started keeps going on the PC even if the page is closed or reloaded.
const dsoToken = folder => { const d = byFolder(folder); return d ? d.token : folder; };

function busySessions(folder) {
  const s = new Set();
  for (const j of state.jobs) if (j.folder === folder) for (const x of j.sessions) s.add(x.toLowerCase());
  return s;
}

function queueFix(folder, session, deleted) {
  let job = state.jobs.find(j => j.folder === folder && j.status === 'waiting');
  if (!job) {
    job = { folder, sessions: new Set(), deleted: [], status: 'waiting' };
    state.jobs.push(job);
    state.bgChain = state.bgChain.then(() => runJob(job));
  }
  job.sessions.add(session);
  if (deleted) job.deleted.push(deleted);
  showJobs();
}

async function runJob(job) {
  job.status = 'running';
  showJobs();
  let log;
  try { log = await api({ action: 'fix' }, { project: job.folder, sessions: [...job.sessions] }); }
  catch (err) { log = { ok: false, error: err.message }; }
  state.jobs = state.jobs.filter(j => j !== job);
  if (!log.ok) state.bgFailed.push({ job, log });   // stays in the box until dismissed
  else state.bgDone = job;
  if (job.folder === state.folder) {
    state.inStep = null;              // the old answer predates the publish; a fresh one follows
    checkInStep();
  }
  showJobs();
}

const jobWhat = job => `${esc(dsoToken(job.folder))} ${[...job.sessions].map(esc).join(', ')}`;
const jobDeleted = job => job.deleted.length === 1 ? `<code>${esc(job.deleted[0])}</code>`
  : job.deleted.length ? `${job.deleted.length} favs` : '';

// The box at the bottom right: the run in progress, then how it ended. A
// success fades after a few seconds; a failure stays, and clicking it shows
// what went wrong. It never touches the notice under the heading, so it is
// the same whichever image or DSO is on screen.
function showJobs() {
  const el = $('bgjob');
  const run = state.jobs.find(j => j.status === 'running');
  const waiting = state.jobs.filter(j => j.status === 'waiting').length;
  clearTimeout(state.bgTimer);
  let html = '', cls = 'bgjob';
  if (run) {
    const del = jobDeleted(run);
    html = `${del ? `Deleted ${del} -- p` : 'P'}ublishing ${jobWhat(run)} and syncing in the background…`
         + (waiting ? ` (${waiting} more waiting)` : '');
  } else if (state.bgFailed.length) {
    cls += ' bad';
    const f = state.bgFailed[state.bgFailed.length - 1];
    const more = state.bgFailed.length > 1 ? ` (+${state.bgFailed.length - 1} earlier)` : '';
    const text = [f.log.publish ? 'publish_images:\n' + f.log.publish : '',
                  f.log.sync && f.log.sync.length ? 'Database sync:\n' + f.log.sync.join('\n') : ''].filter(Boolean).join('\n\n');
    html = `<span class="bghead" data-bgmore>✗ Publishing ${jobWhat(f.job)} failed${more} -- ${f.open ? 'hide' : 'click for'} details</span>`
         + `<button class="bgclose" data-bgclose title="Dismiss">✕</button>`
         + (f.open ? `<div class="bgdetail">${[f.log.error, f.log.syncError].filter(Boolean).map(m => `<div>${esc(m)}</div>`).join('')}`
                     + (text ? `<pre>${esc(text)}</pre>` : '') + '</div>' : '');
  } else if (state.bgDone) {
    cls += ' ok';
    html = `✓ ${jobWhat(state.bgDone)} published and synced`;
    state.bgDone = null;
    state.bgTimer = setTimeout(() => { $('bgjob').hidden = true; }, 6000);
  }
  el.className = cls;
  el.innerHTML = html;
  el.hidden = !html;
  if (state.data) renderInStep();     // the busy sessions' tags come back (or go)
}

$('bgjob').addEventListener('click', e => {
  const f = state.bgFailed[state.bgFailed.length - 1];
  if (e.target.closest('[data-bgclose]')) { if (f) state.bgFailed.pop(); showJobs(); return; }
  if (f && e.target.closest('[data-bgmore]')) { f.open = !f.open; showJobs(); }
});
// A run still waiting its turn only lives in this page.
window.addEventListener('beforeunload', e => {
  if (state.jobs.some(j => j.status === 'waiting')) { e.preventDefault(); e.returnValue = ''; }
});

// ── Viewer ─────────────────────────────────────────────────
function openViewer(i) {
  state.vIndex = i;
  state.zoom = false;
  $('viewer').hidden = false;
  document.body.style.overflow = 'hidden';
  showViewerImage();
}
function closeViewer() {
  $('viewer').hidden = true;
  document.body.style.overflow = '';
  $('vImg').removeAttribute('src');
  if (state.data && state.data.type === 'all') {      // show the pairing the viewer ended on
    const at = state.pairs.findIndex(p => PAIR_TYPES.some(t => p[t] === state.view[state.vIndex]));
    if (at >= 0 && at !== state.pIndex) { state.pIndex = at; renderPair(); }
  }
  const t = $('grid').querySelector(`.tile[data-i="${state.vIndex}"]`);
  if (t) t.scrollIntoView({ block: 'nearest' });
  state.vIndex = -1;
}
function stepViewer(delta) {
  if (!state.view.length) return;
  state.vIndex = (state.vIndex + delta + state.view.length) % state.view.length;
  showViewerImage();
}
function showViewerImage() {
  const img = state.view[state.vIndex];
  const vi = $('vImg');
  setZoom(false);
  // show the cached preview at once, swap in the original when it arrives
  vi.src = imgUrl(img);
  $('vLoading').textContent = 'loading original…';
  const full = new Image();
  const want = state.vIndex;
  full.onload = () => { if (state.vIndex === want) { vi.src = full.src; $('vLoading').textContent = ''; } };
  full.onerror = () => { if (state.vIndex === want) $('vLoading').textContent = 'original failed to load'; };
  full.src = imgUrl(img, true);
  $('vOpen').href = imgUrl(img, true);
  const d = byFolder(state.folder);
  $('vTitle').textContent = `${d ? d.token : ''} · ${fmtDate(img.date)}`;
  $('vInfo').textContent = [state.data.type === 'all' ? TYPE_LABEL[img.type] : '', img.featured ? 'featured' : '',
                            img.hidden ? 'hidden from gallery' : '',
                            img.generated ? 'generated from the _full' : '', img.rig, img.palette, img.frames ? `${img.frames} × ${img.exposure}s` : '',
                            fmtMinutes(img.minutes), aspect(img.width, img.height), img.source || img.file,
                            img.rotate ? (img.rotate > 0 ? 'turned CW' : 'turned CCW') + (img.flip ? ', flipped' : '') : ''].filter(Boolean).join(' · ');
  $('vCount').textContent = `${state.vIndex + 1} / ${state.view.length}`;
  refreshViewerMeta(true);
}
function refreshViewerMeta(force) {
  if ($('viewer').hidden || state.vIndex < 0) return;
  const img = state.view[state.vIndex];
  const ro = !!state.data.ratingsError;
  if (force || !$('vStars').firstChild) $('vStars').outerHTML = starsHtml(img.rating, ro).replace('class="stars', 'id="vStars" class="stars');
  $('vStars').querySelectorAll('button').forEach(b => b.classList.toggle('lit', (img.rating || 0) >= +b.dataset.n));
  const vn = $('vNote');
  vn.readOnly = ro;
  if (force || document.activeElement !== vn) vn.value = img.note || '';
}
function setZoom(on, ev) {
  state.zoom = on;
  const stage = $('vStage');
  const vi = $('vImg');
  let fx = 0.5, fy = 0.5;
  if (on && ev) {
    const r = vi.getBoundingClientRect();
    fx = (ev.clientX - r.left) / r.width; fy = (ev.clientY - r.top) / r.height;
  }
  stage.classList.toggle('zoom', on);
  $('vZoom').textContent = on ? 'Fit' : '100%';
  if (on) {
    requestAnimationFrame(() => {
      stage.scrollLeft = vi.offsetWidth * fx - stage.clientWidth / 2;
      stage.scrollTop = vi.offsetHeight * fy - stage.clientHeight / 2;
    });
  }
}

$('vImg').addEventListener('click', e => setZoom(!state.zoom, e));
$('vZoom').addEventListener('click', () => setZoom(!state.zoom));
$('vClose').addEventListener('click', closeViewer);
$('vPrev').addEventListener('click', e => { e.stopPropagation(); stepViewer(-1); });
$('vNext').addEventListener('click', e => { e.stopPropagation(); stepViewer(1); });
$('viewer').addEventListener('click', e => {
  const star = e.target.closest('#vStars button');
  if (star && !state.data.ratingsError) setRating(state.view[state.vIndex], +star.dataset.n);
});
$('vNote').addEventListener('input', e => {
  const img = state.view[state.vIndex];
  setNote(img, e.target.value, $('vStars').querySelector('.st'));
  refreshTile(state.vIndex);
});

// drag-to-pan when zoomed
(() => {
  const stage = $('vStage');
  let drag = null;
  stage.addEventListener('mousedown', e => {
    if (!state.zoom || e.target.closest('.v-arrow')) return;
    drag = { x: e.clientX, y: e.clientY, l: stage.scrollLeft, t: stage.scrollTop, moved: false };
    e.preventDefault();
  });
  window.addEventListener('mousemove', e => {
    if (!drag) return;
    const dx = e.clientX - drag.x, dy = e.clientY - drag.y;
    if (Math.abs(dx) + Math.abs(dy) > 4) drag.moved = true;
    stage.scrollLeft = drag.l - dx; stage.scrollTop = drag.t - dy;
  });
  window.addEventListener('mouseup', () => { if (drag && drag.moved) stage.dataset.dragged = '1'; drag = null; });
  stage.addEventListener('click', e => {
    if (stage.dataset.dragged) { delete stage.dataset.dragged; e.stopPropagation(); }
  }, true);
})();

// ── Keyboard ───────────────────────────────────────────────
document.addEventListener('keydown', e => {
  const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)
                 && document.activeElement.type !== 'checkbox' && document.activeElement.type !== 'range';
  if (e.ctrlKey || e.metaKey || e.altKey) return;

  if (!$('viewer').hidden) {
    if (e.key === 'Escape') { if (typing) document.activeElement.blur(); else closeViewer(); e.preventDefault(); return; }
    if (typing) return;
    const img = state.view[state.vIndex];
    if (e.key === 'ArrowLeft') stepViewer(-1);
    else if (e.key === 'ArrowRight') stepViewer(1);
    else if (/^[1-5]$/.test(e.key) && !state.data.ratingsError) { img.rating = null; setRating(img, +e.key); }
    else if (e.key === '0' && !state.data.ratingsError) { if (img.rating) setRating(img, img.rating); }  // same star again = clear
    else if (e.key === 'z') setZoom(!state.zoom);
    else if (e.key === 'n') { $('vNote').focus(); }
    else return;
    e.preventDefault();
    return;
  }

  if (typing) {
    if (e.key === 'Escape' && document.activeElement.classList.contains('note')) document.activeElement.blur();
    return;
  }
  // All tab: the arrows step between pairings; Shift+arrow (or the ‹ › buttons) changes DSO
  const pairKeys = state.data && state.data.type === 'all' && state.pairs.length > 1 && !e.shiftKey;
  if (e.key === 'ArrowLeft') pairKeys ? stepPair(-1) : stepDso(-1);
  else if (e.key === 'ArrowRight') pairKeys ? stepPair(1) : stepDso(1);
  else if (e.key === 'ArrowUp') stepType(-1);
  else if (e.key === 'ArrowDown') stepType(1);
  else if (e.key === '/') $('q').focus();
  else if (e.key === 'h') $('optHid').click();
  else if (e.key === '?') setShowKeys(!$('optKeys').checked);
  else return;
  e.preventDefault();
});

// ── Start ──────────────────────────────────────────────────
(async () => {
  applyTileSize();
  try {
    const first = await api({ action: 'dsos' });
    state.dsos = first.dsos;
    state.hosted = !!first.hosted;
    state.local = !!first.canLocal && !state.hosted;   // MyWorks is here: the out-of-step check can run
    const m = $('mode');
    m.hidden = false;
    m.textContent = state.hosted ? 'Published images' : 'MyWorks sessions';
    if (first.canLocal) {
      m.href = '#';
      m.title = state.hosted ? 'Showing public/images. Click for the MyWorks sessions.'
                             : 'Showing the MyWorks sessions. Click for the published images (public/images).';
      m.addEventListener('click', e => {
        e.preventDefault();
        const where = state.folder ? `${encodeURIComponent(state.folder)}/${state.type}` : '';
        location.href = `${BASE}/${where}${state.hosted ? '' : '?site=1'}`;
      });
    }
  } catch (err) {
    $('title').textContent = 'Lightbox';
    $('grid').innerHTML = `<div class="empty">${esc(err.message)}</div>`;
    return;
  }
  state.nav = state.dsos.slice().sort((a, b) => a.folder.toLowerCase().localeCompare(b.folder.toLowerCase()));

  let folder = null;
  if (INIT.q) {
    const r = resolve(INIT.q);
    folder = r.match;
    if (!folder) {
      $('title').textContent = `Nothing matches “${INIT.q}”`;
      $('grid').innerHTML = '<div class="empty">Type a fragment in the search box (or press <kbd>/</kbd>).</div>';
      renderTypes();
      $('q').focus();
      return;
    }
  }
  folder = folder || (byFolder(store.get('folder', '')) ? store.get('folder', '') : null)
                  || (state.nav.find(d => d.counts[state.type] > 0) || state.nav[0])?.folder;
  if (folder) loadDso(folder);
})();
</script>
</body>
</html>
