/* ────────────────────────────────────────────────────────────────────────────
   Database Visualizer — app.js
   ──────────────────────────────────────────────────────────────────────────── */

// ── Constants ─────────────────────────────────────────────────────────────────
const TW  = 230;   // table width
const THH = 40;    // table header height
const TRH = 25;    // table row height

// ── State ─────────────────────────────────────────────────────────────────────
const S = {
  tables:      [],   // [{id, name, cols:[{name,type,is_primary,is_nullable}], x, y}]
  relations:   [],   // [{id, source_table, source_col, target_table, target_col, type}]
  saved:       null, // deep-clone of {tables, relations} at last load/apply
  history:     [],   // [{desc, tables, relations}]
  histIdx:     -1,   // current position
  sel:         null, // {type:'table'|'relation', id}
  mode:        'select',   // 'select' | 'addRel'
  addRelSrc:   null, // table id of source while adding relation
  drag:        null, // {id, dx, dy}  — offset from table origin to pointer
  xform:       { tx: 0, ty: 0, s: 1 },
  panning:     false,
  panPt:       null,
  mouseSVG:    { x: 0, y: 0 }, // last known SVG-space pointer
};

// ── DOM refs ──────────────────────────────────────────────────────────────────
const $  = id => document.getElementById(id);
const svg          = $('canvas');
const root         = $('canvas-root');
const relsLayer    = $('rels-layer');
const tblsLayer    = $('tables-layer');
const ghostLine    = $('ghost-line');
const modeBanner   = $('mode-banner');
const modeText     = $('mode-text');
const historyList  = $('history-list');
const statusMsg    = $('status-msg');
const changesBadge = $('changes-badge');
const modalBg      = $('modal-bg');

// ── SVG helpers ───────────────────────────────────────────────────────────────
function svgEl(tag, attrs = {}) {
  const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  return el;
}

function clientToCanvas(cx, cy) {
  const { tx, ty, s } = S.xform;
  const rect = svg.getBoundingClientRect();
  return { x: (cx - rect.left - tx) / s, y: (cy - rect.top - ty) / s };
}

function applyXform() {
  const { tx, ty, s } = S.xform;
  root.setAttribute('transform', `translate(${tx},${ty}) scale(${s})`);
}

// ── Geometry ──────────────────────────────────────────────────────────────────
function tableRect(t) {
  return { x: t.x, y: t.y, w: TW, h: THH + t.cols.length * TRH };
}

function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

function bestEdge(rect, toX, toY) {
  const cx = rect.x + rect.w / 2, cy = rect.y + rect.h / 2;
  const nx = (toX - cx) / (rect.w / 2);
  const ny = (toY - cy) / (rect.h / 2);
  return Math.abs(nx) >= Math.abs(ny)
    ? (nx > 0 ? 'right' : 'left')
    : (ny > 0 ? 'bottom' : 'top');
}

function edgePt(rect, edge, ox, oy) {
  const cx = rect.x + rect.w / 2;
  const cy = rect.y + rect.h / 2;
  switch (edge) {
    case 'right':  return { x: rect.x + rect.w, y: clamp(oy, rect.y + 14, rect.y + rect.h - 14) };
    case 'left':   return { x: rect.x,           y: clamp(oy, rect.y + 14, rect.y + rect.h - 14) };
    case 'bottom': return { x: clamp(ox, rect.x + 20, rect.x + rect.w - 20), y: rect.y + rect.h };
    case 'top':    return { x: clamp(ox, rect.x + 20, rect.x + rect.w - 20), y: rect.y };
  }
}

function relPath(relOrNull, srcT, tgtT) {
  const sr = tableRect(srcT), tr = tableRect(tgtT);
  const scx = sr.x + sr.w / 2, scy = sr.y + sr.h / 2;
  const tcx = tr.x + tr.w / 2, tcy = tr.y + tr.h / 2;
  const se  = bestEdge(sr, tcx, tcy);
  const te  = bestEdge(tr, scx, scy);
  const sp  = edgePt(sr, se, tcx, tcy);
  const tp  = edgePt(tr, te, scx, scy);
  const d   = Math.max(60, Math.abs(tp.x - sp.x) * 0.45, Math.abs(tp.y - sp.y) * 0.45);
  const offsets = { right:[d,0], left:[-d,0], bottom:[0,d], top:[0,-d] };
  const [sdx, sdy] = offsets[se];
  const [tdx, tdy] = offsets[te];
  const mx = (sp.x + tp.x) / 2, my = (sp.y + tp.y) / 2;
  return {
    d: `M ${sp.x} ${sp.y} C ${sp.x+sdx} ${sp.y+sdy} ${tp.x+tdx} ${tp.y+tdy} ${tp.x} ${tp.y}`,
    mx, my,
  };
}

// ── Render ────────────────────────────────────────────────────────────────────
function render() {
  renderRelations();
  renderTables();
  updateToolbar();
  updateHistoryList();
}

function renderTables() {
  tblsLayer.innerHTML = '';
  for (const t of S.tables) tblsLayer.appendChild(buildTable(t));
}

function buildTable(t) {
  const h = THH + t.cols.length * TRH;
  const g = svgEl('g', {
    class: 'table-group' + (S.sel?.type === 'table' && S.sel.id === t.id ? ' selected' : '')
          + (S.mode === 'addRel' && S.addRelSrc === t.id ? ' add-rel-source' : ''),
    id: `tg-${t.id}`,
    transform: `translate(${t.x},${t.y})`,
    'data-id': t.id,
  });

  // Background
  g.appendChild(svgEl('rect', { class: 'table-bg', x:0, y:0, width:TW, height:h, rx:8, ry:8 }));

  // Header fill (top-rounded only trick: rounded rect + square rect overlap)
  g.appendChild(svgEl('rect', { class:'table-header-bg', x:0, y:0, width:TW, height:THH, rx:8, ry:8 }));
  g.appendChild(svgEl('rect', { class:'table-header-bg', x:0, y:THH-8, width:TW, height:8 }));

  // Table name
  const tn = svgEl('text', { class:'table-name', x: TW/2, y: THH/2+1, 'text-anchor':'middle', 'dominant-baseline':'middle' });
  tn.textContent = t.name;
  g.appendChild(tn);

  // Columns
  t.cols.forEach((c, i) => {
    const cy = THH + i * TRH;
    const rg = svgEl('g', { transform:`translate(0,${cy})` });

    // Row bg
    rg.appendChild(svgEl('rect', { class:'col-row-bg' + (i % 2 ? ' alt' : ''), x:0, y:0, width:TW, height:TRH }));

    // Divider
    if (i > 0) rg.appendChild(svgEl('line', { class:'col-divider', x1:0, y1:0, x2:TW, y2:0 }));

    // PK marker
    if (c.is_primary) {
      const pk = svgEl('text', { class:'col-pk', x:8, y:TRH/2+1, 'dominant-baseline':'middle', 'font-size':'9' });
      pk.textContent = 'PK';
      rg.appendChild(pk);
    }

    // Name
    const nm = svgEl('text', { class:'col-name', x: c.is_primary ? 26 : 10, y:TRH/2+1, 'dominant-baseline':'middle' });
    nm.textContent = c.name;
    rg.appendChild(nm);

    // Type
    const tp = svgEl('text', { class:'col-type', x:TW-8, y:TRH/2+1, 'text-anchor':'end', 'dominant-baseline':'middle' });
    tp.textContent = c.type.length > 10 ? c.type.slice(0,9)+'…' : c.type;
    rg.appendChild(tp);

    g.appendChild(rg);
  });

  // Bottom rounded corners fix
  if (t.cols.length) {
    g.appendChild(svgEl('rect', { fill:'none', stroke:'var(--border)', 'stroke-width':'1.5',
      x:0, y:0, width:TW, height:h, rx:8, ry:8, 'pointer-events':'none' }));
  }

  // Events
  g.addEventListener('mousedown', onTableMouseDown);
  g.addEventListener('click', onTableClick, { capture: true });

  return g;
}

function renderRelations() {
  relsLayer.innerHTML = '';
  for (const rel of S.relations) {
    const srcT = S.tables.find(t => t.id === rel.source_table);
    const tgtT = S.tables.find(t => t.id === rel.target_table);
    if (!srcT || !tgtT) continue;
    relsLayer.appendChild(buildRelation(rel, srcT, tgtT));
  }
}

function buildRelation(rel, srcT, tgtT) {
  const { d, mx, my } = relPath(rel, srcT, tgtT);
  const isSel = S.sel?.type === 'relation' && S.sel.id === rel.id;
  const typeClass = 't-' + rel.type;

  const g = svgEl('g', { class:'rel-group' + (isSel ? ' selected' : ''), id:`rg-${rel.id}`, 'data-id': rel.id });

  // Visible path
  const path = svgEl('path', { class:`rel-path ${typeClass}${isSel?' selected':''}`, d });
  g.appendChild(path);

  // Wide invisible hit area
  const hit = svgEl('path', { class:'rel-hit', d });
  hit.addEventListener('click', onRelClick);
  hit.addEventListener('dblclick', e => { e.stopPropagation(); openModal(rel); });
  g.appendChild(hit);

  // Label
  const typeLabel = { 'one-to-one':'1:1','one-to-many':'1:N','many-to-many':'N:N' }[rel.type] || rel.type;
  const lbl = svgEl('text', { class:'rel-label', x: mx, y: my - 5, 'text-anchor':'middle' });
  lbl.textContent = typeLabel;
  g.appendChild(lbl);

  return g;
}

// ── Table events ──────────────────────────────────────────────────────────────
function onTableMouseDown(e) {
  if (e.button !== 0) return;
  if (S.mode === 'addRel') return; // handled in click
  e.stopPropagation();
  const id = e.currentTarget.dataset.id;
  const t  = S.tables.find(x => x.id === id);
  if (!t) return;
  const { x, y } = clientToCanvas(e.clientX, e.clientY);
  S.drag = { id, dx: x - t.x, dy: y - t.y, startX: t.x, startY: t.y, moved: false };
  e.currentTarget.classList.add('dragging');
}

function onTableClick(e) {
  if (S.drag?.moved) { e.stopPropagation(); return; } // suppress if was dragging
  if (S.mode !== 'addRel') {
    e.stopPropagation();
    const id = e.currentTarget.dataset.id;
    selectItem('table', id);
    return;
  }

  // Add-relation mode
  e.stopPropagation();
  const id = e.currentTarget.dataset.id;
  if (!S.addRelSrc) {
    S.addRelSrc = id;
    modeText.textContent = `Source: "${id}" — now click the target table`;
    highlightTable(id, 'add-rel-source');
  } else if (S.addRelSrc !== id) {
    // Pre-populate modal with both tables selected
    openModal(null, S.addRelSrc, id);
  }
}

// ── Relation events ───────────────────────────────────────────────────────────
function onRelClick(e) {
  e.stopPropagation();
  const id = +e.currentTarget.parentElement.dataset.id;
  selectItem('relation', id);
}

// ── Canvas events ─────────────────────────────────────────────────────────────
svg.addEventListener('mousedown', e => {
  if (e.button === 1 || (e.button === 0 && !S.drag)) {
    S.panning = true;
    S.panPt   = { x: e.clientX - S.xform.tx, y: e.clientY - S.xform.ty };
    svg.classList.add('panning');
  }
});

svg.addEventListener('mousemove', e => {
  const cvs = clientToCanvas(e.clientX, e.clientY);
  S.mouseSVG = cvs;

  // Ghost line when adding relation after source selected
  if (S.mode === 'addRel' && S.addRelSrc) {
    const srcT = S.tables.find(t => t.id === S.addRelSrc);
    if (srcT) {
      const sr  = tableRect(srcT);
      const scx = sr.x + sr.w / 2, scy = sr.y + sr.h / 2;
      const se  = bestEdge(sr, cvs.x, cvs.y);
      const sp  = edgePt(sr, se, cvs.x, cvs.y);
      const { tx, ty, s } = S.xform;
      const rect = svg.getBoundingClientRect();
      ghostLine.setAttribute('x1', tx + sp.x * s);
      ghostLine.setAttribute('y1', ty + sp.y * s);
      ghostLine.setAttribute('x2', e.clientX - rect.left);
      ghostLine.setAttribute('y2', e.clientY - rect.top);
      ghostLine.style.display = '';
    }
  } else {
    ghostLine.style.display = 'none';
  }

  if (S.drag) {
    const t = S.tables.find(x => x.id === S.drag.id);
    if (!t) return;
    const nx = cvs.x - S.drag.dx;
    const ny = cvs.y - S.drag.dy;
    if (Math.abs(nx - S.drag.startX) > 2 || Math.abs(ny - S.drag.startY) > 2) {
      S.drag.moved = true;
    }
    t.x = nx;
    t.y = ny;
    // Move table element
    const el = document.getElementById(`tg-${t.id}`);
    if (el) el.setAttribute('transform', `translate(${t.x},${t.y})`);
    // Redraw only relations that touch this table
    updateRelationsFor(t.id);
    return;
  }

  if (S.panning) {
    S.xform.tx = e.clientX - S.panPt.x;
    S.xform.ty = e.clientY - S.panPt.y;
    applyXform();
  }
});

svg.addEventListener('mouseup', e => {
  if (S.drag) {
    if (S.drag.moved) {
      const t = S.tables.find(x => x.id === S.drag.id);
      if (t) {
        pushHistory(`Moved table "${t.name}"`);
        autoSavePositions();
      }
    }
    const el = document.getElementById(`tg-${S.drag.id}`);
    if (el) el.classList.remove('dragging');
    S.drag = null;
  }
  if (S.panning) {
    S.panning = false;
    svg.classList.remove('panning');
    S.panPt = null;
  }
});

svg.addEventListener('click', e => {
  if (e.target === svg || e.target === root || e.target === relsLayer || e.target === tblsLayer) {
    selectItem(null, null);
    if (S.mode === 'addRel' && !S.addRelSrc) exitAddRelMode();
  }
});

svg.addEventListener('wheel', e => {
  e.preventDefault();
  const factor = e.deltaY < 0 ? 1.1 : 0.909;
  const rect   = svg.getBoundingClientRect();
  const ox = e.clientX - rect.left;
  const oy = e.clientY - rect.top;
  const ns = clamp(S.xform.s * factor, 0.1, 4);
  const ratio = ns / S.xform.s;
  S.xform.tx = ox - ratio * (ox - S.xform.tx);
  S.xform.ty = oy - ratio * (oy - S.xform.ty);
  S.xform.s  = ns;
  applyXform();
}, { passive: false });

// ── Keyboard ──────────────────────────────────────────────────────────────────
document.addEventListener('keydown', e => {
  const mod = e.ctrlKey || e.metaKey;
  if (mod && e.key === 'z' && !e.shiftKey) { e.preventDefault(); undo(); return; }
  if (mod && (e.key === 'y' || (e.key === 'z' && e.shiftKey))) { e.preventDefault(); redo(); return; }
  if ((e.key === 'Delete' || e.key === 'Backspace') && S.sel?.type === 'relation') {
    if (document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'SELECT') {
      deleteSelectedRelation();
    }
  }
  if (e.key === 'Escape') {
    if (S.mode === 'addRel') exitAddRelMode();
    selectItem(null, null);
    modalBg.classList.add('hidden');
  }
});

// ── Selection ─────────────────────────────────────────────────────────────────
function selectItem(type, id) {
  S.sel = type ? { type, id } : null;
  render();
}

function highlightTable(id, cls) {
  document.querySelectorAll('.table-group').forEach(el => {
    el.classList.remove('add-rel-source', 'add-rel-target');
    if (el.dataset.id === id) el.classList.add(cls);
  });
}

// ── Update only affected relations (performance) ───────────────────────────────
function updateRelationsFor(tableId) {
  for (const rel of S.relations) {
    if (rel.source_table !== tableId && rel.target_table !== tableId) continue;
    const srcT = S.tables.find(t => t.id === rel.source_table);
    const tgtT = S.tables.find(t => t.id === rel.target_table);
    if (!srcT || !tgtT) continue;
    const existing = document.getElementById(`rg-${rel.id}`);
    if (!existing) continue;
    const { d, mx, my } = relPath(rel, srcT, tgtT);
    existing.querySelectorAll('path').forEach(p => p.setAttribute('d', d));
    const lbl = existing.querySelector('text');
    if (lbl) { lbl.setAttribute('x', mx); lbl.setAttribute('y', my - 5); }
  }
}

// ── Add relation mode ─────────────────────────────────────────────────────────
function enterAddRelMode() {
  S.mode = 'addRel';
  S.addRelSrc = null;
  svg.classList.add('add-rel-mode');
  modeBanner.classList.remove('hidden');
  modeText.textContent = 'Click the source table';
  $('btn-add-rel').classList.add('active');
}

function exitAddRelMode() {
  S.mode = 'select';
  S.addRelSrc = null;
  svg.classList.remove('add-rel-mode');
  modeBanner.classList.add('hidden');
  ghostLine.style.display = 'none';
  $('btn-add-rel').classList.remove('active');
  render();
}

// ── History ───────────────────────────────────────────────────────────────────
function pushHistory(desc) {
  // Truncate redo future
  S.history = S.history.slice(0, S.histIdx + 1);
  S.history.push({ desc, tables: deepClone(S.tables), relations: deepClone(S.relations) });
  S.histIdx = S.history.length - 1;
  updateToolbar();
  updateHistoryList();
  markDirty();
}

function undo() {
  if (S.histIdx <= 0) return;
  S.histIdx--;
  restoreHistory(S.histIdx);
}

function redo() {
  if (S.histIdx >= S.history.length - 1) return;
  S.histIdx++;
  restoreHistory(S.histIdx);
}

function restoreHistory(idx) {
  const snap = S.history[idx];
  S.tables    = deepClone(snap.tables);
  S.relations = deepClone(snap.relations);
  render();
  markDirty();
}

// ── Actions ───────────────────────────────────────────────────────────────────
function addRelation(rel) {
  rel.id = Date.now(); // temp id until persisted
  S.relations.push(rel);
  pushHistory(`Added relation: ${rel.source_table} → ${rel.target_table} (${relTypeLabel(rel.type)})`);
  render();
}

function modifyRelation(id, changes) {
  const rel = S.relations.find(r => r.id === id);
  if (!rel) return;
  Object.assign(rel, changes);
  pushHistory(`Modified relation: ${rel.source_table} → ${rel.target_table}`);
  render();
}

function deleteSelectedRelation() {
  if (!S.sel || S.sel.type !== 'relation') return;
  const rel = S.relations.find(r => r.id === S.sel.id);
  if (!rel) return;
  S.relations = S.relations.filter(r => r.id !== S.sel.id);
  S.sel = null;
  pushHistory(`Deleted relation: ${rel.source_table} → ${rel.target_table}`);
  render();
}

function relTypeLabel(type) {
  return { 'one-to-one':'1:1','one-to-many':'1:N','many-to-many':'N:N' }[type] || type;
}

// ── Modal (add / edit relation) ───────────────────────────────────────────────
function openModal(editRel = null, srcId = null, tgtId = null) {
  if (S.mode === 'addRel') exitAddRelMode();

  $('modal-title').textContent = editRel ? 'Edit Relation' : 'Add Relation';

  // Populate table selects
  const tables = [...S.tables].sort((a, b) => a.name.localeCompare(b.name));
  populateSelect('f-src-table', tables.map(t => ({ value: t.id, label: t.name })), srcId || editRel?.source_table);
  populateSelect('f-tgt-table', tables.map(t => ({ value: t.id, label: t.name })), tgtId || editRel?.target_table);

  updateColSelect('f-src-table', 'f-src-col', editRel?.source_col);
  updateColSelect('f-tgt-table', 'f-tgt-col', editRel?.target_col);

  $('f-type').value = editRel?.type || 'one-to-many';
  modalBg.dataset.editId = editRel ? editRel.id : '';
  modalBg.classList.remove('hidden');
}

function populateSelect(selId, options, selected) {
  const el = $(selId);
  el.innerHTML = '';
  for (const { value, label } of options) {
    const opt = document.createElement('option');
    opt.value = value;
    opt.textContent = label;
    if (value === selected) opt.selected = true;
    el.appendChild(opt);
  }
}

function updateColSelect(tableSel, colSel, selectedCol = null) {
  const tableId = $(tableSel).value;
  const t = S.tables.find(x => x.id === tableId);
  const el = $(colSel);
  el.innerHTML = '';
  if (t) {
    for (const c of t.cols) {
      const opt = document.createElement('option');
      opt.value = c.name;
      opt.textContent = c.name + ' (' + c.type + ')';
      if (c.name === selectedCol) opt.selected = true;
      el.appendChild(opt);
    }
  }
}

$('f-src-table').addEventListener('change', () => updateColSelect('f-src-table', 'f-src-col'));
$('f-tgt-table').addEventListener('change', () => updateColSelect('f-tgt-table', 'f-tgt-col'));

$('modal-form').addEventListener('submit', e => {
  e.preventDefault();
  const rel = {
    source_table: $('f-src-table').value,
    source_col:   $('f-src-col').value,
    target_table: $('f-tgt-table').value,
    target_col:   $('f-tgt-col').value,
    type:         $('f-type').value,
  };
  const editId = modalBg.dataset.editId;
  if (editId) {
    modifyRelation(+editId, rel);
  } else {
    addRelation(rel);
  }
  modalBg.classList.add('hidden');
});

$('modal-cancel').addEventListener('click', () => modalBg.classList.add('hidden'));
modalBg.addEventListener('click', e => { if (e.target === modalBg) modalBg.classList.add('hidden'); });

// ── Toolbar wiring ────────────────────────────────────────────────────────────
$('btn-add-rel').addEventListener('click', () => {
  if (S.mode === 'addRel') exitAddRelMode();
  else enterAddRelMode();
});

$('btn-del').addEventListener('click', deleteSelectedRelation);
$('btn-undo').addEventListener('click', undo);
$('btn-redo').addEventListener('click', redo);
$('mode-cancel').addEventListener('click', exitAddRelMode);

$('btn-submit').addEventListener('click', applyChanges);
$('btn-discard').addEventListener('click', discardChanges);
$('btn-export').addEventListener('click', () => { window.open('api/export.php', '_blank'); });

$('btn-fit').addEventListener('click', fitView);
$('btn-history').addEventListener('click', () => {
  const p = $('history-panel');
  p.classList.toggle('hidden');
});
$('btn-close-history').addEventListener('click', () => $('history-panel').classList.add('hidden'));

function updateToolbar() {
  const hasDirty  = isDirty();
  const hasSel    = S.sel?.type === 'relation';
  const canUndo   = S.histIdx > 0;
  const canRedo   = S.histIdx < S.history.length - 1;

  $('btn-del').disabled     = !hasSel;
  $('btn-undo').disabled    = !canUndo;
  $('btn-redo').disabled    = !canRedo;
  $('btn-submit').disabled  = !hasDirty;
  $('btn-discard').disabled = !hasDirty;

  changesBadge.classList.toggle('hidden', !hasDirty);
}

// ── History panel ─────────────────────────────────────────────────────────────
function updateHistoryList() {
  historyList.innerHTML = '';
  S.history.forEach((h, i) => {
    const li = document.createElement('li');
    li.className = (i === S.histIdx ? 'current' : '') + (i > S.histIdx ? ' future' : '');
    li.innerHTML = `<div>${escHtml(h.desc)}</div>`;
    li.addEventListener('click', () => {
      S.histIdx = i;
      restoreHistory(i);
    });
    historyList.appendChild(li);
  });
  // Scroll to current
  const cur = historyList.querySelector('.current');
  if (cur) cur.scrollIntoView({ block: 'nearest' });
}

// ── Dirty detection ───────────────────────────────────────────────────────────
function isDirty() {
  if (!S.saved) return false;
  return JSON.stringify(canonicalState()) !== JSON.stringify(canonicalSaved());
}

function canonicalState() {
  return {
    tables:    [...S.tables].sort((a,b) => a.id.localeCompare(b.id)).map(t => ({ id:t.id, x:Math.round(t.x), y:Math.round(t.y) })),
    relations: [...S.relations].map(r => ({ source_table:r.source_table, source_col:r.source_col, target_table:r.target_table, target_col:r.target_col, type:r.type })).sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b))),
  };
}

function canonicalSaved() {
  return {
    tables:    [...S.saved.tables].sort((a,b) => a.id.localeCompare(b.id)).map(t => ({ id:t.id, x:Math.round(t.x), y:Math.round(t.y) })),
    relations: [...S.saved.relations].map(r => ({ source_table:r.source_table, source_col:r.source_col, target_table:r.target_table, target_col:r.target_col, type:r.type })).sort((a,b)=>JSON.stringify(a).localeCompare(JSON.stringify(b))),
  };
}

function markDirty() { updateToolbar(); }

// ── Apply / Discard ───────────────────────────────────────────────────────────
async function applyChanges() {
  setStatus('Applying changes…');
  try {
    const savedRels  = S.saved.relations;
    const currentRels = S.relations;

    const savedIds   = new Set(savedRels.map(r => r.id));
    const currentIds = new Set(currentRels.map(r => r.id));

    // Relations that existed before (numeric IDs = real DB ids)
    const isRealId = id => typeof id === 'number' && !String(id).startsWith('17') || String(id).length < 13; // temp ids are Date.now()
    const isTempId = id => String(id).length >= 13; // Date.now() length

    const addedRels    = currentRels.filter(r => isTempId(r.id));
    const removedRels  = savedRels.filter(r => !currentIds.has(r.id) && !isTempId(r.id));
    const modifiedRels = currentRels.filter(r => {
      if (isTempId(r.id)) return false;
      const orig = savedRels.find(x => x.id === r.id);
      if (!orig) return false;
      return orig.source_table !== r.source_table || orig.source_col !== r.source_col ||
             orig.target_table !== r.target_table || orig.target_col !== r.target_col ||
             orig.type !== r.type;
    });

    const payload = {
      tables:           S.tables,
      addedRelations:   addedRels,
      removedRelations: removedRels.map(r => r.id),
      modifiedRelations: modifiedRels,
    };

    const res  = await fetch('api/apply.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify(payload) });
    const data = await res.json();
    if (!res.ok || data.error) throw new Error(data.error || 'Server error');

    // Update relations with real IDs from DB
    S.relations = data.relations;
    S.saved = deepClone({ tables: S.tables, relations: S.relations });
    pushHistory('Applied changes to database');
    render();

    if (data.schema_errors && data.schema_errors.length) {
      setStatus('Metadata saved, but schema errors: ' + data.schema_errors.join('; '));
    } else if (data.rebuilt_tables && data.rebuilt_tables.length) {
      setStatus('Applied. Schema updated for: ' + data.rebuilt_tables.join(', ') + '.');
    } else {
      setStatus('Changes applied successfully.');
    }
  } catch (err) {
    setStatus('Error: ' + err.message);
    console.error(err);
  }
}

function discardChanges() {
  if (!S.saved) return;
  S.tables    = deepClone(S.saved.tables);
  S.relations = deepClone(S.saved.relations);
  pushHistory('Discarded changes');
  render();
  setStatus('Changes discarded.');
}

// ── Auto-save positions (debounced) ──────────────────────────────────────────
let _posSaveTimer = null;
function autoSavePositions() {
  clearTimeout(_posSaveTimer);
  _posSaveTimer = setTimeout(async () => {
    try {
      await fetch('api/schema.php', { method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({ tables: S.tables }) });
    } catch (_) {}
  }, 1200);
}

// ── Fit view ──────────────────────────────────────────────────────────────────
function fitView() {
  if (!S.tables.length) return;
  let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
  for (const t of S.tables) {
    const r = tableRect(t);
    minX = Math.min(minX, r.x); minY = Math.min(minY, r.y);
    maxX = Math.max(maxX, r.x + r.w); maxY = Math.max(maxY, r.y + r.h);
  }
  const pad = 60;
  const svgW = svg.clientWidth || 1200;
  const svgH = svg.clientHeight || 700;
  const cw = maxX - minX + 2*pad, ch = maxY - minY + 2*pad;
  const s  = clamp(Math.min(svgW / cw, svgH / ch), 0.1, 1);
  S.xform  = { s, tx: (svgW - cw * s) / 2 - (minX - pad) * s, ty: (svgH - ch * s) / 2 - (minY - pad) * s };
  applyXform();
}

// ── Load schema ───────────────────────────────────────────────────────────────
async function loadSchema() {
  setStatus('Loading schema…');
  try {
    const res  = await fetch('api/schema.php');
    const data = await res.json();
    if (!res.ok || data.error) throw new Error(data.error || 'Failed to load schema');
    S.tables    = data.tables;
    S.relations = data.relations;
    S.saved     = deepClone({ tables: S.tables, relations: S.relations });
    // Seed history with initial state
    S.history   = [{ desc: 'Initial state', tables: deepClone(S.tables), relations: deepClone(S.relations) }];
    S.histIdx   = 0;
    render();
    fitView();
    setStatus(`Loaded ${S.tables.length} tables, ${S.relations.length} relations.`);
  } catch (err) {
    setStatus('Error loading schema: ' + err.message);
    console.error(err);
  }
}

// ── Utilities ─────────────────────────────────────────────────────────────────
function deepClone(o) { return JSON.parse(JSON.stringify(o)); }
function setStatus(msg) { statusMsg.textContent = msg; }
function escHtml(s) { return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

// ── Boot ──────────────────────────────────────────────────────────────────────
loadSchema();
