<?php
/**
 * KALI CALENDAR - Unified Calendar & Task Manager
 * Views: Day, Week, Month, Year
 * Integrates: User reminders, tasks, cron jobs
 */
require_once 'config.php';
requireLogin();
require_once 'includes/db.php';

$page_title = '📅 Calendar';
require_once 'includes/header.php';
?>

<style>
/* ── Calendar Layout ── */
.cal-toolbar {
    display: flex; align-items: center; justify-content: space-between;
    flex-wrap: wrap; gap: 10px; margin-bottom: 16px;
}
.cal-toolbar-left { display: flex; align-items: center; gap: 8px; }
.cal-toolbar-right { display: flex; align-items: center; gap: 8px; }

.cal-nav-btn {
    background: var(--bg-card); border: 1px solid var(--border); color: var(--text-primary);
    padding: 7px 14px; border-radius: var(--radius-sm); cursor: pointer; font-size: 0.85rem;
    transition: all var(--transition);
}
.cal-nav-btn:hover { border-color: var(--accent); color: var(--accent); }

.cal-title { font-size: 1.2rem; font-weight: 700; color: var(--accent); min-width: 200px; text-align: center; }

.cal-view-tabs { display: flex; gap: 2px; background: var(--bg-secondary); border-radius: var(--radius-sm); padding: 2px; }
.cal-view-tab {
    padding: 6px 16px; border-radius: var(--radius-sm); cursor: pointer;
    font-size: 0.8rem; font-weight: 500; color: var(--text-secondary);
    background: transparent; border: none; transition: all var(--transition);
}
.cal-view-tab.active { background: var(--accent); color: var(--bg-primary); font-weight: 600; }
.cal-view-tab:hover:not(.active) { color: var(--text-primary); }

.cal-filters { display: flex; gap: 6px; flex-wrap: wrap; }
.cal-filter-chip {
    padding: 4px 12px; border-radius: 20px; font-size: 0.72rem; font-weight: 600;
    cursor: pointer; border: 1px solid var(--border); background: transparent;
    color: var(--text-secondary); transition: all var(--transition);
}
.cal-filter-chip.active { border-color: var(--accent); color: var(--accent); background: var(--accent-dim); }
.cal-filter-chip:hover:not(.active) { border-color: var(--text-muted); }

/* ── Month Grid ── */
.cal-month-grid {
    display: grid; grid-template-columns: repeat(7, 1fr);
    border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden;
    background: var(--bg-card);
}
.cal-day-header {
    padding: 10px; text-align: center; font-size: 0.75rem; font-weight: 600;
    color: var(--accent); background: var(--bg-secondary); text-transform: uppercase;
    letter-spacing: 0.05em; border-bottom: 1px solid var(--border);
}
.cal-day {
    min-height: 100px; padding: 6px; border-right: 1px solid var(--border);
    border-bottom: 1px solid var(--border); cursor: pointer;
    transition: background var(--transition); position: relative;
}
.cal-day:nth-child(7n) { border-right: none; }
.cal-day:hover { background: rgba(255,255,255,0.03); }
.cal-day.other-month { opacity: 0.3; }
.cal-day.today { background: var(--accent-dim); }
.cal-day.today .cal-day-num { color: var(--accent); font-weight: 700; }
.cal-day-num { font-size: 0.82rem; font-weight: 500; color: var(--text-secondary); margin-bottom: 4px; }

.cal-event {
    padding: 2px 6px; margin: 1px 0; border-radius: 3px; font-size: 0.68rem;
    font-weight: 500; cursor: pointer; overflow: hidden; text-overflow: ellipsis;
    white-space: nowrap; transition: filter var(--transition); position: relative;
}
.cal-event:hover { filter: brightness(1.3); }
.cal-event.inactive { opacity: 0.4; text-decoration: line-through; }
.cal-event.completed { opacity: 0.5; text-decoration: line-through; }
.cal-event-more { font-size: 0.65rem; color: var(--text-muted); padding: 2px 6px; cursor: pointer; }

/* ── Week View ── */
.cal-week-grid {
    display: grid; grid-template-columns: 60px repeat(7, 1fr);
    border: 1px solid var(--border); border-radius: var(--radius-lg); overflow: hidden;
    background: var(--bg-card);
}
.cal-week-time {
    padding: 4px 8px; font-size: 0.7rem; color: var(--text-muted); font-family: var(--mono);
    text-align: right; border-right: 1px solid var(--border); border-bottom: 1px solid var(--border);
    height: 48px; display: flex; align-items: flex-start; justify-content: flex-end;
}
.cal-week-cell {
    border-right: 1px solid var(--border); border-bottom: 1px solid var(--border);
    min-height: 48px; padding: 2px; position: relative;
}
.cal-week-cell:nth-child(8n) { border-right: none; }
.cal-week-header {
    padding: 10px; text-align: center; font-size: 0.78rem; font-weight: 600;
    background: var(--bg-secondary); border-bottom: 1px solid var(--border);
    border-right: 1px solid var(--border);
}
.cal-week-header.today { color: var(--accent); }

/* ── Day View ── */
.cal-day-view {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    overflow: hidden;
}
.cal-day-hour {
    display: grid; grid-template-columns: 60px 1fr;
    border-bottom: 1px solid var(--border); min-height: 56px;
}
.cal-day-hour-label {
    padding: 4px 8px; font-size: 0.75rem; color: var(--text-muted); font-family: var(--mono);
    text-align: right; border-right: 1px solid var(--border);
    display: flex; align-items: flex-start; justify-content: flex-end;
}
.cal-day-hour-content { padding: 4px 8px; position: relative; }

/* ── Year View ── */
.cal-year-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; }
.cal-mini-month {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius);
    padding: 12px; cursor: pointer; transition: border-color var(--transition);
}
.cal-mini-month:hover { border-color: var(--accent); }
.cal-mini-month-title { font-size: 0.85rem; font-weight: 600; color: var(--accent); margin-bottom: 8px; text-align: center; }
.cal-mini-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 1px; }
.cal-mini-day { font-size: 0.6rem; text-align: center; padding: 2px; color: var(--text-muted); border-radius: 2px; }
.cal-mini-day.today { background: var(--accent); color: var(--bg-primary); font-weight: 700; }
.cal-mini-day.has-event { color: var(--blue); font-weight: 600; }
.cal-mini-day-header { font-size: 0.55rem; color: var(--text-muted); text-align: center; font-weight: 600; }

/* ── Task Sidebar ── */
.cal-layout { display: grid; grid-template-columns: 1fr 320px; gap: 16px; }
@media (max-width: 1000px) { .cal-layout { grid-template-columns: 1fr; } }

.cal-sidebar { display: flex; flex-direction: column; gap: 12px; }

.cal-task-list {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 16px; max-height: 500px; overflow-y: auto;
}
.cal-task-list-title { font-size: 0.9rem; font-weight: 600; color: var(--accent); margin-bottom: 12px; }

.cal-task-item {
    display: flex; align-items: flex-start; gap: 8px; padding: 8px 0;
    border-bottom: 1px solid var(--border); font-size: 0.82rem;
}
.cal-task-item:last-child { border-bottom: none; }
.cal-task-check {
    width: 18px; height: 18px; border-radius: 50%; border: 2px solid var(--border);
    cursor: pointer; flex-shrink: 0; margin-top: 2px; transition: all var(--transition);
    display: flex; align-items: center; justify-content: center; font-size: 0.6rem;
}
.cal-task-check:hover { border-color: var(--accent); }
.cal-task-check.done { background: var(--accent); border-color: var(--accent); color: var(--bg-primary); }
.cal-task-info { flex: 1; }
.cal-task-title { color: var(--text-primary); font-weight: 500; }
.cal-task-title.done { text-decoration: line-through; opacity: 0.5; }
.cal-task-meta { font-size: 0.7rem; color: var(--text-muted); margin-top: 2px; }
.cal-task-actions { display: flex; gap: 4px; }
.cal-task-btn {
    background: none; border: none; cursor: pointer; font-size: 0.75rem;
    color: var(--text-muted); padding: 2px 4px; transition: color var(--transition);
}
.cal-task-btn:hover { color: var(--text-primary); }
.cal-task-btn.delete:hover { color: var(--red); }

.cal-priority-high { border-left: 3px solid var(--red); padding-left: 8px; }
.cal-priority-normal { border-left: 3px solid var(--blue); padding-left: 8px; }
.cal-priority-low { border-left: 3px solid var(--text-muted); padding-left: 8px; }

/* ── Modal ── */
.cal-modal-overlay {
    position: fixed; top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(0,0,0,0.7); z-index: 1000; display: none;
    align-items: center; justify-content: center;
}
.cal-modal-overlay.show { display: flex; }
.cal-modal {
    background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius-lg);
    padding: 28px; width: 480px; max-width: 95vw; max-height: 90vh; overflow-y: auto;
}
.cal-modal h3 { color: var(--accent); margin-bottom: 20px; font-size: 1.1rem; }
.cal-modal-row { margin-bottom: 14px; }
.cal-modal-row label { display: block; font-size: 0.8rem; color: var(--text-secondary); margin-bottom: 4px; font-weight: 500; }
.cal-modal-row input, .cal-modal-row select, .cal-modal-row textarea {
    width: 100%; padding: 8px 12px; font-size: 0.88rem;
}
.cal-modal-row textarea { min-height: 60px; resize: vertical; }
.cal-modal-row-inline { display: flex; gap: 10px; }
.cal-modal-row-inline > div { flex: 1; }
.cal-modal-actions { display: flex; gap: 8px; justify-content: flex-end; margin-top: 20px; }

.cal-toggle {
    position: relative; width: 40px; height: 22px; background: var(--bg-secondary);
    border-radius: 11px; cursor: pointer; border: 1px solid var(--border); transition: all var(--transition);
}
.cal-toggle.on { background: var(--accent-dim); border-color: var(--accent); }
.cal-toggle-dot {
    position: absolute; top: 2px; left: 2px; width: 16px; height: 16px;
    background: var(--text-muted); border-radius: 50%; transition: all var(--transition);
}
.cal-toggle.on .cal-toggle-dot { left: 20px; background: var(--accent); }

/* ── Cron Legend ── */
.cal-legend { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 12px; }
.cal-legend-item { display: flex; align-items: center; gap: 6px; font-size: 0.75rem; color: var(--text-secondary); }
.cal-legend-dot { width: 10px; height: 10px; border-radius: 3px; }
</style>

<!-- TOOLBAR -->
<div class="cal-toolbar">
    <div class="cal-toolbar-left">
        <button class="cal-nav-btn" onclick="calNav(-1)">◀</button>
        <button class="cal-nav-btn" onclick="calToday()">Today</button>
        <button class="cal-nav-btn" onclick="calNav(1)">▶</button>
        <span class="cal-title" id="calTitle"></span>
    </div>
    <div class="cal-toolbar-right">
        <div class="cal-filters">
            <button class="cal-filter-chip active" data-filter="all" onclick="setFilter(this,'all')">All</button>
            <button class="cal-filter-chip" data-filter="reminders" onclick="setFilter(this,'reminders')">Reminders</button>
            <button class="cal-filter-chip" data-filter="tasks" onclick="setFilter(this,'tasks')">Tasks</button>
            <button class="cal-filter-chip" data-filter="cron" onclick="setFilter(this,'cron')">Cron Jobs</button>
        </div>
        <div class="cal-view-tabs">
            <button class="cal-view-tab" onclick="setView('day')">Day</button>
            <button class="cal-view-tab active" onclick="setView('month')">Month</button>
            <button class="cal-view-tab" onclick="setView('week')">Week</button>
            <button class="cal-view-tab" onclick="setView('year')">Year</button>
        </div>
        <button class="btn btn-sm" onclick="openCreateModal()">+ New</button>
    </div>
</div>

<!-- LEGEND -->
<div class="cal-legend">
    <div class="cal-legend-item"><div class="cal-legend-dot" style="background: var(--accent);"></div> Reminder</div>
    <div class="cal-legend-item"><div class="cal-legend-dot" style="background: #ffc107;"></div> Task</div>
    <div class="cal-legend-item"><div class="cal-legend-dot" style="background: #00d4ff;"></div> Cron Job</div>
    <div class="cal-legend-item"><div class="cal-legend-dot" style="background: #a78bfa;"></div> Event</div>
    <div class="cal-legend-item"><div class="cal-legend-dot" style="background: #ff4444;"></div> High Priority</div>
</div>

<!-- MAIN LAYOUT -->
<div class="cal-layout">
    <div>
        <div id="calendarView"></div>
    </div>
    <div class="cal-sidebar">
        <div class="cal-task-list" id="taskSidebar">
            <div class="cal-task-list-title">📋 Upcoming Tasks</div>
            <div id="taskList"><p class="text-muted text-sm">Loading...</p></div>
        </div>
        <div class="cal-task-list">
            <div class="cal-task-list-title">⏰ Today</div>
            <div id="todayList"><p class="text-muted text-sm">Loading...</p></div>
        </div>
    </div>
</div>

<!-- CREATE/EDIT MODAL -->
<div class="cal-modal-overlay" id="eventModal">
    <div class="cal-modal">
        <h3 id="modalTitle">📅 New Event</h3>
        <input type="hidden" id="editId" value="">
        <div class="cal-modal-row">
            <label>Title</label>
            <input type="text" id="evTitle" placeholder="Remind me to...">
        </div>
        <div class="cal-modal-row">
            <label>Description</label>
            <textarea id="evDesc" placeholder="Details (optional)"></textarea>
        </div>
        <div class="cal-modal-row">
            <label>📍 Location</label>
            <div style="display:flex;gap:6px;align-items:center;">
                <input type="text" id="evLocation" placeholder="Address or place name (optional)" style="flex:1;">
                <button type="button" class="cal-modal-btn" onclick="openLocationMap()" title="Open in Google Maps" style="padding:6px 10px;font-size:0.85rem;background:#1a73e8;color:#fff;border:none;border-radius:6px;cursor:pointer;white-space:nowrap;">🗺️ Map</button>
            </div>
        </div>
        <div class="cal-modal-row-inline">
            <div class="cal-modal-row">
                <label>Type</label>
                <select id="evType">
                    <option value="reminder">⏰ Reminder</option>
                    <option value="task">📋 Task</option>
                    <option value="event">📅 Event</option>
                </select>
            </div>
            <div class="cal-modal-row">
                <label>Priority</label>
                <select id="evPriority">
                    <option value="low">Low</option>
                    <option value="normal" selected>Normal</option>
                    <option value="high">High</option>
                </select>
            </div>
        </div>
        <div class="cal-modal-row-inline">
            <div class="cal-modal-row">
                <label>Date</label>
                <input type="date" id="evDate">
            </div>
            <div class="cal-modal-row">
                <label>Time</label>
                <input type="time" id="evTime">
            </div>
        </div>
        <div class="cal-modal-row-inline">
            <div class="cal-modal-row">
                <label>End Date</label>
                <input type="date" id="evEndDate">
            </div>
            <div class="cal-modal-row">
                <label>End Time</label>
                <input type="time" id="evEndTime">
            </div>
        </div>
        <div class="cal-modal-row-inline">
            <div class="cal-modal-row">
                <label>Recurrence</label>
                <select id="evRecurrence">
                    <option value="none">None</option>
                    <option value="daily">Daily</option>
                    <option value="weekly">Weekly</option>
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </select>
            </div>
            <div class="cal-modal-row">
                <label>Notify (min before)</label>
                <input type="number" id="evNotifyMin" value="15" min="0" max="1440">
            </div>
        </div>
        <div class="cal-modal-row" style="display:flex; align-items:center; gap:12px;">
            <label style="margin:0;">Telegram Notification</label>
            <div class="cal-toggle on" id="evNotifyTg" onclick="this.classList.toggle('on')">
                <div class="cal-toggle-dot"></div>
            </div>
            <label style="margin:0;">Active</label>
            <div class="cal-toggle on" id="evActive" onclick="this.classList.toggle('on')">
                <div class="cal-toggle-dot"></div>
            </div>
        </div>
        <div class="cal-modal-row">
            <label>Color</label>
            <div style="display:flex; gap:6px;">
                <span class="color-pick" data-color="var(--accent)" style="width:24px;height:24px;border-radius:50%;background:var(--accent);cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
                <span class="color-pick" data-color="#00d4ff" style="width:24px;height:24px;border-radius:50%;background:#00d4ff;cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
                <span class="color-pick" data-color="#ffc107" style="width:24px;height:24px;border-radius:50%;background:#ffc107;cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
                <span class="color-pick" data-color="#ff69b4" style="width:24px;height:24px;border-radius:50%;background:#ff69b4;cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
                <span class="color-pick" data-color="#a78bfa" style="width:24px;height:24px;border-radius:50%;background:#a78bfa;cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
                <span class="color-pick" data-color="#ff4444" style="width:24px;height:24px;border-radius:50%;background:#ff4444;cursor:pointer;border:2px solid transparent;" onclick="pickColor(this)"></span>
            </div>
        </div>
        <div class="cal-modal-actions">
            <button class="btn btn-outline btn-sm" onclick="closeModal()">Cancel</button>
            <button class="btn btn-sm" id="deleteBtn" style="display:none;background:var(--red);" onclick="deleteEvent()">Delete</button>
            <button class="btn btn-sm" onclick="saveEvent()">Save</button>
        </div>
    </div>
</div>

<script>
// ── State ──
let currentView = 'month';
let currentDate = new Date();
let allEvents = [];
let cronJobs = [];
let activeFilter = 'all';
let selectedColor = 'var(--accent)';

const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const DAYS = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

// ── Init ──
document.addEventListener('DOMContentLoaded', () => {
    loadAll();
});

async function loadAll() {
    await Promise.all([loadEvents(), loadCron(), loadToday()]);
    render();
}

async function loadEvents() {
    const range = getDateRange();
    try {
        const r = await fetch(`calendar_api.php?action=list&start=${range.start}&end=${range.end}`);
        const d = await r.json();
        if (d.ok) {
            allEvents = [...(d.events || []), ...(d.recurring || [])];
        }
    } catch(e) { console.error('Load events failed:', e); }
}

async function loadCron() {
    try {
        const r = await fetch('calendar_api.php?action=cron');
        const d = await r.json();
        if (d.ok) cronJobs = d.cron_jobs || [];
    } catch(e) {}
}

async function loadToday() {
    try {
        const r = await fetch('calendar_api.php?action=today');
        const d = await r.json();
        if (d.ok) {
            renderTodayList(d.today || []);
            renderTaskList(d.upcoming || []);
        }
    } catch(e) {}
}

function getDateRange() {
    const y = currentDate.getFullYear(), m = currentDate.getMonth();
    if (currentView === 'month') {
        const first = new Date(y, m, 1);
        const last = new Date(y, m + 1, 0);
        // Extend to cover full weeks
        const startDay = first.getDay();
        const start = new Date(first); start.setDate(start.getDate() - startDay);
        const endDay = last.getDay();
        const end = new Date(last); end.setDate(end.getDate() + (6 - endDay));
        return { start: fmt(start), end: fmt(end) };
    } else if (currentView === 'week') {
        const day = currentDate.getDay();
        const start = new Date(currentDate); start.setDate(start.getDate() - day);
        const end = new Date(start); end.setDate(end.getDate() + 6);
        return { start: fmt(start), end: fmt(end) };
    } else if (currentView === 'day') {
        return { start: fmt(currentDate), end: fmt(currentDate) };
    } else {
        return { start: `${y}-01-01`, end: `${y}-12-31` };
    }
}

function fmt(d) {
    return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
}

function fmtToday() { return fmt(new Date()); }

// ── Navigation ──
function calNav(dir) {
    if (currentView === 'month') currentDate.setMonth(currentDate.getMonth() + dir);
    else if (currentView === 'week') currentDate.setDate(currentDate.getDate() + dir * 7);
    else if (currentView === 'day') currentDate.setDate(currentDate.getDate() + dir);
    else if (currentView === 'year') currentDate.setFullYear(currentDate.getFullYear() + dir);
    loadAll();
}

function calToday() {
    currentDate = new Date();
    loadAll();
}

function setView(v) {
    currentView = v;
    document.querySelectorAll('.cal-view-tab').forEach(t => t.classList.remove('active'));
    document.querySelector(`.cal-view-tab[onclick="setView('${v}')"]`).classList.add('active');
    loadAll();
}

function setFilter(el, f) {
    activeFilter = f;
    document.querySelectorAll('.cal-filter-chip').forEach(c => c.classList.remove('active'));
    el.classList.add('active');
    render();
}

// ── Render ──
function render() {
    const y = currentDate.getFullYear(), m = currentDate.getMonth(), d = currentDate.getDate();
    const container = document.getElementById('calendarView');

    if (currentView === 'month') {
        document.getElementById('calTitle').textContent = `${MONTHS[m]} ${y}`;
        container.innerHTML = renderMonth(y, m);
    } else if (currentView === 'week') {
        const day = currentDate.getDay();
        const start = new Date(currentDate); start.setDate(start.getDate() - day);
        const end = new Date(start); end.setDate(end.getDate() + 6);
        document.getElementById('calTitle').textContent = `${MONTHS[start.getMonth()]} ${start.getDate()} – ${MONTHS[end.getMonth()]} ${end.getDate()}, ${y}`;
        container.innerHTML = renderWeek(start);
    } else if (currentView === 'day') {
        document.getElementById('calTitle').textContent = `${DAYS[currentDate.getDay()]}, ${MONTHS[m]} ${d}, ${y}`;
        container.innerHTML = renderDay(currentDate);
    } else {
        document.getElementById('calTitle').textContent = `${y}`;
        container.innerHTML = renderYear(y);
    }
}

function getEventsForDate(dateStr) {
    let events = allEvents.filter(e => e.event_date === dateStr);

    // Add cron jobs that run on this date
    if (activeFilter === 'all' || activeFilter === 'cron') {
        const dateObj = new Date(dateStr + 'T12:00:00');
        cronJobs.forEach(cj => {
            if (!cj.enabled && activeFilter !== 'all') return;
            const sched = cj.schedule;
            let show = false;

            if (sched.kind === 'cron' && sched.expr) {
                show = cronMatchesDate(sched.expr, dateObj);
            } else if (sched.kind === 'every') {
                show = true; // recurring, show on all days
            } else if (sched.kind === 'at' && sched.atMs) {
                const atDate = new Date(sched.atMs);
                show = fmt(atDate) === dateStr;
            }

            if (show) {
                events.push({
                    ...cj,
                    event_date: dateStr,
                    event_type: 'cron',
                    status: cj.enabled ? 'active' : 'disabled',
                    active: cj.enabled ? 1 : 0,
                });
            }
        });
    }

    // Apply filter
    if (activeFilter === 'reminders') events = events.filter(e => e.event_type === 'reminder');
    else if (activeFilter === 'tasks') events = events.filter(e => e.event_type === 'task');
    else if (activeFilter === 'cron') events = events.filter(e => e.event_type === 'cron');

    return events;
}

function cronMatchesDate(expr, date) {
    // Simple cron matching for display: minute hour dom month dow
    const parts = expr.split(/\s+/);
    if (parts.length < 5) return false;
    const [, , dom, month, dow] = parts;

    const d = date.getDate(), m = date.getMonth() + 1, w = date.getDay();

    if (month !== '*' && parseInt(month) !== m) return false;
    if (dom !== '*' && parseInt(dom) !== d) return false;
    if (dow !== '*' && parseInt(dow) !== w) return false;
    return true;
}

function eventColor(ev) {
    if (ev.event_type === 'cron') return ev.color || '#00d4ff';
    if (ev.priority === 'high') return '#ff4444';
    return ev.color || 'var(--accent)';
}

function eventHTML(ev, compact) {
    const color = eventColor(ev);
    const cls = [
        'cal-event',
        !ev.active || ev.active === 0 ? 'inactive' : '',
        ev.status === 'completed' ? 'completed' : ''
    ].filter(Boolean).join(' ');

    const icon = ev.event_type === 'cron' ? '⚙️' : ev.event_type === 'task' ? '📋' : ev.event_type === 'event' ? '📅' : '⏰';
    const time = ev.event_time ? ev.event_time.substring(0,5) + ' ' : '';
    const onclick = ev.event_type === 'cron' ? '' : `onclick="openEditModal(${ev.id})"`;

    return `<div class="${cls}" style="background:${color}22;color:${color};border-left:2px solid ${color};" ${onclick} title="${ev.title}">${icon} ${compact ? '' : time}${ev.title}</div>`;
}

// ── Month View ──
function renderMonth(y, m) {
    const first = new Date(y, m, 1);
    const last = new Date(y, m + 1, 0);
    const startDay = first.getDay();
    const today = fmtToday();

    let html = '<div class="cal-month-grid">';
    DAYS.forEach(d => html += `<div class="cal-day-header">${d}</div>`);

    // Previous month days
    const prevLast = new Date(y, m, 0);
    for (let i = startDay - 1; i >= 0; i--) {
        const day = prevLast.getDate() - i;
        const dateStr = fmt(new Date(y, m - 1, day));
        html += `<div class="cal-day other-month" onclick="jumpToDay('${dateStr}')"><div class="cal-day-num">${day}</div></div>`;
    }

    // Current month
    for (let d = 1; d <= last.getDate(); d++) {
        const dateStr = fmt(new Date(y, m, d));
        const isToday = dateStr === today ? ' today' : '';
        const events = getEventsForDate(dateStr);
        const maxShow = 3;

        html += `<div class="cal-day${isToday}" onclick="jumpToDay('${dateStr}')">`;
        html += `<div class="cal-day-num">${d}</div>`;
        events.slice(0, maxShow).forEach(ev => html += eventHTML(ev, true));
        if (events.length > maxShow) html += `<div class="cal-event-more">+${events.length - maxShow} more</div>`;
        html += '</div>';
    }

    // Next month fill
    const totalCells = startDay + last.getDate();
    const remaining = (7 - (totalCells % 7)) % 7;
    for (let d = 1; d <= remaining; d++) {
        const dateStr = fmt(new Date(y, m + 1, d));
        html += `<div class="cal-day other-month" onclick="jumpToDay('${dateStr}')"><div class="cal-day-num">${d}</div></div>`;
    }

    html += '</div>';
    return html;
}

// ── Week View ──
function renderWeek(startDate) {
    const today = fmtToday();
    let html = '<div class="cal-week-grid">';

    // Header row
    html += '<div class="cal-week-header" style="border-right:1px solid var(--border);">Time</div>';
    for (let i = 0; i < 7; i++) {
        const d = new Date(startDate); d.setDate(d.getDate() + i);
        const dateStr = fmt(d);
        const isToday = dateStr === today ? ' today' : '';
        html += `<div class="cal-week-header${isToday}">${DAYS[i]}<br>${d.getDate()}</div>`;
    }

    // Hour rows
    for (let h = 6; h <= 22; h++) {
        const label = h === 0 ? '12 AM' : h < 12 ? h + ' AM' : h === 12 ? '12 PM' : (h-12) + ' PM';
        html += `<div class="cal-week-time">${label}</div>`;
        for (let i = 0; i < 7; i++) {
            const d = new Date(startDate); d.setDate(d.getDate() + i);
            const dateStr = fmt(d);
            const events = getEventsForDate(dateStr).filter(ev => {
                if (!ev.event_time) return h === 9; // default to 9am
                return parseInt(ev.event_time.split(':')[0]) === h;
            });
            html += '<div class="cal-week-cell">';
            events.forEach(ev => html += eventHTML(ev, false));
            html += '</div>';
        }
    }

    html += '</div>';
    return html;
}

// ── Day View ──
function renderDay(date) {
    const dateStr = fmt(date);
    let html = '<div class="cal-day-view">';

    for (let h = 0; h <= 23; h++) {
        const label = h === 0 ? '12 AM' : h < 12 ? h + ' AM' : h === 12 ? '12 PM' : (h-12) + ' PM';
        const events = getEventsForDate(dateStr).filter(ev => {
            if (!ev.event_time) return h === 9;
            return parseInt(ev.event_time.split(':')[0]) === h;
        });

        html += '<div class="cal-day-hour">';
        html += `<div class="cal-day-hour-label">${label}</div>`;
        html += '<div class="cal-day-hour-content">';
        events.forEach(ev => html += eventHTML(ev, false));
        html += '</div></div>';
    }

    html += '</div>';
    return html;
}

// ── Year View ──
function renderYear(y) {
    const today = fmtToday();
    let html = '<div class="cal-year-grid">';

    for (let m = 0; m < 12; m++) {
        html += `<div class="cal-mini-month" onclick="currentDate=new Date(${y},${m},1);setView('month')">`;
        html += `<div class="cal-mini-month-title">${MONTHS[m]}</div>`;
        html += '<div class="cal-mini-grid">';

        DAYS.forEach(d => html += `<div class="cal-mini-day-header">${d[0]}</div>`);

        const first = new Date(y, m, 1);
        const last = new Date(y, m + 1, 0);

        for (let i = 0; i < first.getDay(); i++) html += '<div class="cal-mini-day"></div>';

        for (let d = 1; d <= last.getDate(); d++) {
            const dateStr = fmt(new Date(y, m, d));
            const isToday = dateStr === today ? ' today' : '';
            const events = getEventsForDate(dateStr);
            const hasEvent = events.length > 0 ? ' has-event' : '';
            html += `<div class="cal-mini-day${isToday}${hasEvent}">${d}</div>`;
        }

        html += '</div></div>';
    }

    html += '</div>';
    return html;
}

function jumpToDay(dateStr) {
    currentDate = new Date(dateStr + 'T12:00:00');
    setView('day');
}

// ── Task Sidebar ──
function renderTodayList(events) {
    const el = document.getElementById('todayList');
    if (!events.length) { el.innerHTML = '<p class="text-muted text-sm">Nothing scheduled today</p>'; return; }
    el.innerHTML = events.map(ev => taskItemHTML(ev)).join('');
}

function renderTaskList(events) {
    const el = document.getElementById('taskList');
    if (!events.length) { el.innerHTML = '<p class="text-muted text-sm">No upcoming tasks</p>'; return; }
    el.innerHTML = events.map(ev => taskItemHTML(ev)).join('');
}

function taskItemHTML(ev) {
    const done = ev.status === 'completed';
    const pClass = `cal-priority-${ev.priority || 'normal'}`;
    const time = ev.event_time ? ev.event_time.substring(0,5) : '';
    const icon = ev.event_type === 'task' ? '📋' : ev.event_type === 'event' ? '📅' : '⏰';

    return `<div class="cal-task-item ${pClass}">
        <div class="cal-task-check ${done?'done':''}" onclick="toggleComplete(${ev.id})">${done?'✓':''}</div>
        <div class="cal-task-info">
            <div class="cal-task-title ${done?'done':''}">${icon} ${ev.title}</div>
            <div class="cal-task-meta">${ev.event_date} ${time} ${!ev.active?'· 🔇 Inactive':''}${ev.location ? ` · <a href="https://www.google.com/maps/search/${encodeURIComponent(ev.location)}" target="_blank" style="color:#1a73e8;text-decoration:none;" title="Open in Google Maps">📍 ${ev.location}</a>` : ''}</div>
        </div>
        <div class="cal-task-actions">
            <button class="cal-task-btn" onclick="openEditModal(${ev.id})" title="Edit">✏️</button>
            <button class="cal-task-btn" onclick="toggleActive(${ev.id})" title="Toggle active">${ev.active?'🔔':'🔇'}</button>
            <button class="cal-task-btn delete" onclick="deleteEventDirect(${ev.id})" title="Delete">🗑️</button>
        </div>
    </div>`;
}

// ── Modal ──
function openCreateModal(dateStr) {
    document.getElementById('modalTitle').textContent = '📅 New Event';
    document.getElementById('editId').value = '';
    document.getElementById('evTitle').value = '';
    document.getElementById('evDesc').value = '';
    document.getElementById('evLocation').value = '';
    document.getElementById('evType').value = 'reminder';
    document.getElementById('evPriority').value = 'normal';
    document.getElementById('evDate').value = dateStr || fmt(currentDate);
    document.getElementById('evTime').value = '';
    document.getElementById('evEndDate').value = '';
    document.getElementById('evEndTime').value = '';
    document.getElementById('evRecurrence').value = 'none';
    document.getElementById('evNotifyMin').value = '15';
    document.getElementById('evNotifyTg').classList.add('on');
    document.getElementById('evActive').classList.add('on');
    document.getElementById('deleteBtn').style.display = 'none';
    selectedColor = 'var(--accent)';
    updateColorPicks();
    document.getElementById('eventModal').classList.add('show');
}

function openEditModal(id) {
    const ev = allEvents.find(e => e.id === id);
    if (!ev) return;

    document.getElementById('modalTitle').textContent = '✏️ Edit Event';
    document.getElementById('editId').value = ev.id;
    document.getElementById('evTitle').value = ev.title;
    document.getElementById('evDesc').value = ev.description || '';
    document.getElementById('evLocation').value = ev.location || '';
    document.getElementById('evType').value = ev.event_type;
    document.getElementById('evPriority').value = ev.priority || 'normal';
    document.getElementById('evDate').value = ev.event_date;
    document.getElementById('evTime').value = ev.event_time || '';
    document.getElementById('evEndDate').value = ev.end_date || '';
    document.getElementById('evEndTime').value = ev.end_time || '';
    document.getElementById('evRecurrence').value = ev.recurrence || 'none';
    document.getElementById('evNotifyMin').value = ev.notify_minutes_before || 15;

    const tgEl = document.getElementById('evNotifyTg');
    ev.notify_telegram ? tgEl.classList.add('on') : tgEl.classList.remove('on');
    const actEl = document.getElementById('evActive');
    ev.active ? actEl.classList.add('on') : actEl.classList.remove('on');

    selectedColor = ev.color || 'var(--accent)';
    updateColorPicks();
    document.getElementById('deleteBtn').style.display = 'inline-flex';
    document.getElementById('eventModal').classList.add('show');
}

function closeModal() {
    document.getElementById('eventModal').classList.remove('show');
}

function openLocationMap() {
    const loc = document.getElementById('evLocation').value.trim();
    if (loc) {
        window.open('https://www.google.com/maps/search/' + encodeURIComponent(loc), '_blank');
    } else {
        Swal.fire({ icon: 'info', title: 'No location', text: 'Enter an address or place name first.',
            background: '#1a1f2e', color: '#e5e7eb', timer: 2000, showConfirmButton: false });
    }
}

function pickColor(el) {
    selectedColor = el.dataset.color;
    updateColorPicks();
}

function updateColorPicks() {
    document.querySelectorAll('.color-pick').forEach(c => {
        c.style.borderColor = c.dataset.color === selectedColor ? '#fff' : 'transparent';
    });
}

async function saveEvent() {
    const id = document.getElementById('editId').value;
    const data = new FormData();
    data.append('action', id ? 'update' : 'create');
    if (id) data.append('id', id);
    data.append('title', document.getElementById('evTitle').value);
    data.append('description', document.getElementById('evDesc').value);
    data.append('location', document.getElementById('evLocation').value);
    data.append('event_type', document.getElementById('evType').value);
    data.append('event_date', document.getElementById('evDate').value);
    data.append('event_time', document.getElementById('evTime').value);
    data.append('end_date', document.getElementById('evEndDate').value);
    data.append('end_time', document.getElementById('evEndTime').value);
    data.append('priority', document.getElementById('evPriority').value);
    data.append('recurrence', document.getElementById('evRecurrence').value);
    data.append('notify_minutes_before', document.getElementById('evNotifyMin').value);
    data.append('notify_telegram', document.getElementById('evNotifyTg').classList.contains('on') ? 1 : 0);
    data.append('active', document.getElementById('evActive').classList.contains('on') ? 1 : 0);
    data.append('color', selectedColor);

    try {
        const r = await fetch('calendar_api.php', { method: 'POST', body: data });
        const d = await r.json();
        if (d.ok) {
            closeModal();
            loadAll();
            Swal.fire({ icon: 'success', title: id ? 'Updated' : 'Created', timer: 1200, showConfirmButton: false,
                background: '#1a1f2e', color: '#e5e7eb' });
        } else {
            Swal.fire({ icon: 'error', title: 'Error', text: d.error,
                background: '#1a1f2e', color: '#e5e7eb' });
        }
    } catch(e) { console.error(e); }
}

async function deleteEvent() {
    const id = document.getElementById('editId').value;
    if (!id) return;
    const result = await Swal.fire({
        title: 'Delete this event?', icon: 'warning', showCancelButton: true,
        confirmButtonColor: '#ff4444', confirmButtonText: 'Delete',
        background: '#1a1f2e', color: '#e5e7eb'
    });
    if (result.isConfirmed) {
        const data = new FormData();
        data.append('action', 'delete');
        data.append('id', id);
        await fetch('calendar_api.php', { method: 'POST', body: data });
        closeModal();
        loadAll();
    }
}

async function deleteEventDirect(id) {
    const data = new FormData();
    data.append('action', 'delete');
    data.append('id', id);
    await fetch('calendar_api.php', { method: 'POST', body: data });
    loadAll();
}

async function toggleComplete(id) {
    const data = new FormData();
    data.append('action', 'complete');
    data.append('id', id);
    await fetch('calendar_api.php', { method: 'POST', body: data });
    loadAll();
}

async function toggleActive(id) {
    const data = new FormData();
    data.append('action', 'toggle');
    data.append('id', id);
    await fetch('calendar_api.php', { method: 'POST', body: data });
    loadAll();
}

// Close modal on overlay click
document.getElementById('eventModal').addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// Keyboard shortcut
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') closeModal();
    if (e.key === 'n' && !e.ctrlKey && !e.metaKey && document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'TEXTAREA') {
        openCreateModal();
    }
});
</script>

<?php require_once 'includes/footer.php'; ?>
