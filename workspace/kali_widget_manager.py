#!/usr/bin/env python3
"""
KALI WIDGET MANAGER — Live Canvas for Chat2
=============================================
Kali calls this to spawn floating widgets in the Chat2 dashboard.
Widgets appear as draggable panels on the same screen while chatting.

Widget types:
  html        — render any HTML/CSS/JS (mockups, animations, UI prototypes)
  timer       — countdown or stopwatch
  live_output — stream a bg_task's output in real-time
  code        — syntax-highlighted code with optional run button
  chart       — simple data visualization (JSON data → canvas chart)

Usage (Python API):
    from kali_widget_manager import WidgetManager
    wm = WidgetManager()
    wid = wm.spawn('timer', title='25 min focus', data={'seconds': 1500})
    wid = wm.spawn('html', title='Login Mockup', data={'html': '<html>...'})
    wid = wm.spawn('code', title='test.py', data={'code': 'print("hi")', 'lang': 'python'})
    wm.update(wid, data={'progress': 50})
    wm.close(wid)

Usage (CLI):
    python3 kali_widget_manager.py --spawn timer --title "25 min" --seconds 1500
    python3 kali_widget_manager.py --spawn html --title "Mockup" --file /tmp/mockup.html
    python3 kali_widget_manager.py --spawn code --title "snippet.py" --code 'print("hi")' --lang python
    python3 kali_widget_manager.py --list
    python3 kali_widget_manager.py --close <widget_id>
    python3 kali_widget_manager.py --close-all
"""

import json
import hashlib
import time
import argparse
import sys
import subprocess
from pathlib import Path
from datetime import datetime

WORKSPACE = Path.home() / '.openclaw' / 'workspace'
WIDGETS_DIR = WORKSPACE / 'widgets'
ACTIVE_FILE = WIDGETS_DIR / '_active.json'   # index of all live widgets
BG_TASKS_DIR = WORKSPACE / 'dashboard' / 'bg_tasks'
LIBRARY_DIR  = WIDGETS_DIR / 'library'
LIBRARY_FILE = LIBRARY_DIR / '_library.json'  # saved widget library index


class WidgetManager:

    def __init__(self):
        WIDGETS_DIR.mkdir(parents=True, exist_ok=True)

    def _widget_id(self):
        return 'w_' + hashlib.md5(f"{time.time()}".encode()).hexdigest()[:8]

    def _now(self):
        return datetime.now().strftime('%Y-%m-%d %H:%M:%S')

    def _load_active(self):
        if ACTIVE_FILE.exists():
            try:
                data = json.loads(ACTIVE_FILE.read_text()); return data if isinstance(data, dict) else {}
            except Exception:
                pass
        return {}

    def _save_active(self, active):
        ACTIVE_FILE.write_text(json.dumps(active, indent=2))

    def spawn(self, widget_type, title='Widget', data=None, position=None):
        """
        Spawn a new widget. Returns widget_id.

        widget_type: 'html' | 'timer' | 'live_output' | 'code' | 'chart'
        title:       shown in the widget header bar
        data:        dict with type-specific content (see below)
        position:    {'x': px, 'y': px} — optional, defaults to center

        Data schemas:
          html:        {'html': '<full html string>'}
          timer:       {'seconds': 1500, 'mode': 'countdown'|'stopwatch', 'label': ''}
          live_output: {'task_id': 'dtask_xxx', 'command': 'nmap ...'}
          code:        {'code': '...', 'lang': 'python', 'runnable': True}
          chart:       {'labels': [...], 'values': [...], 'chart_type': 'bar'|'line'}
        """
        wid = self._widget_id()
        widget = {
            'id': wid,
            'type': widget_type,
            'title': title,
            'data': data or {},
            'status': 'active',
            'position': position,
            'created_at': self._now(),
            'updated_at': self._now(),
        }

        # Write individual widget file
        widget_file = WIDGETS_DIR / f'{wid}.json'
        widget_file.write_text(json.dumps(widget, indent=2))

        # Update active index
        active = self._load_active()
        active[wid] = {
            'id': wid,
            'type': widget_type,
            'title': title,
            'status': 'active',
            'created_at': self._now(),
        }
        self._save_active(active)

        return wid

    def update(self, widget_id, data=None, title=None, status=None):
        """Update a widget's data or status."""
        widget_file = WIDGETS_DIR / f'{widget_id}.json'
        if not widget_file.exists():
            return False

        widget = json.loads(widget_file.read_text())
        if data is not None:
            widget['data'].update(data)
        if title is not None:
            widget['title'] = title
        if status is not None:
            widget['status'] = status
        widget['updated_at'] = self._now()
        widget_file.write_text(json.dumps(widget, indent=2))

        # Update active index
        active = self._load_active()
        if widget_id in active:
            if title:
                active[widget_id]['title'] = title
            if status:
                active[widget_id]['status'] = status
            self._save_active(active)

        return True

    def close(self, widget_id):
        """Mark a widget as closed (dashboard will remove it)."""
        self.update(widget_id, status='closed')
        active = self._load_active()
        if widget_id in active:
            del active[widget_id]
            self._save_active(active)
        return True

    def close_all(self):
        """Close all active widgets."""
        active = self._load_active()
        for wid in list(active.keys()):
            self.close(wid)

    def list_active(self):
        """Return list of active widgets."""
        active = self._load_active()
        return [v for v in active.values() if v.get('status') == 'active']

    def get(self, widget_id):
        """Get full widget data."""
        widget_file = WIDGETS_DIR / f'{widget_id}.json'
        if widget_file.exists():
            return json.loads(widget_file.read_text())
        return None

    def launch_command(self, command, title='Live Output'):
        """
        Launch a shell command in the background, stream output to a widget.
        Returns widget_id.
        """
        wid = self._widget_id()
        out_file = WIDGETS_DIR / f'{wid}.out'
        done_file = WIDGETS_DIR / f'{wid}.done'

        wrapper = (
            f'{{ {command}; echo "EXIT:$?"; }} > {out_file} 2>&1; '
            f'touch {done_file}'
        )
        subprocess.Popen(
            ['bash', '-c', wrapper],
            close_fds=True,
            start_new_session=True,          # detach from parent process group
            stdin=subprocess.DEVNULL,        # no inherited stdin
            stdout=subprocess.DEVNULL,       # output goes to out_file, not PHP
            stderr=subprocess.DEVNULL,
        )

        data = {
            'command': command,
            'out_file': str(out_file),
            'done_file': str(done_file),
            'task_id': wid,
        }
        widget = {
            'id': wid,
            'type': 'live_output',
            'title': title,
            'data': data,
            'status': 'active',
            'position': None,
            'created_at': self._now(),
            'updated_at': self._now(),
        }
        (WIDGETS_DIR / f'{wid}.json').write_text(json.dumps(widget, indent=2))

        active = self._load_active()
        active[wid] = {'id': wid, 'type': 'live_output', 'title': title,
                       'status': 'active', 'created_at': self._now()}
        self._save_active(active)
        return wid

    # ── Library (saved widgets) ───────────────────────────────────────────────

    def _load_library(self):
        LIBRARY_DIR.mkdir(parents=True, exist_ok=True)
        if LIBRARY_FILE.exists():
            try:
                return json.loads(LIBRARY_FILE.read_text())
            except Exception:
                pass
        return {}

    def _save_library(self, lib):
        LIBRARY_DIR.mkdir(parents=True, exist_ok=True)
        LIBRARY_FILE.write_text(json.dumps(lib, indent=2))

    def library_save(self, widget_type, title, data, category='General', description=''):
        """Save a widget to the library for later reuse. Returns lib_id."""
        lib_id = 'lib_' + hashlib.md5(f"{title}{time.time()}".encode()).hexdigest()[:10]
        entry = {
            'id': lib_id,
            'type': widget_type,
            'title': title,
            'description': description,
            'category': category,
            'data': data,
            'created_at': self._now(),
            'updated_at': self._now(),
            'launch_count': 0,
            'last_launched': None,
        }
        lib_file = LIBRARY_DIR / f'{lib_id}.json'
        lib_file.write_text(json.dumps(entry, indent=2))

        lib = self._load_library()
        lib[lib_id] = {k: entry[k] for k in
                       ('id', 'type', 'title', 'description', 'category',
                        'created_at', 'updated_at', 'launch_count', 'last_launched')}
        self._save_library(lib)
        return lib_id

    def library_launch(self, lib_id):
        """Launch a saved library widget. Returns active widget_id."""
        lib_file = LIBRARY_DIR / f'{lib_id}.json'
        if not lib_file.exists():
            return None, 'Not found'
        try:
            entry = json.loads(lib_file.read_text())
        except (json.JSONDecodeError, OSError) as e:
            return None, f'Failed to read widget: {e}'

        wtype = entry.get('type', 'html')
        wtitle = entry.get('title', 'Widget')
        wdata = entry.get('data') or {}

        # Spawn it
        if wtype == 'live_output':
            cmd = wdata.get('command', '') if isinstance(wdata, dict) else ''
            wid = self.launch_command(cmd, title=wtitle)
        else:
            wid = self.spawn(wtype, title=wtitle, data=wdata)

        # Update launch stats
        entry['launch_count'] = entry.get('launch_count', 0) + 1
        entry['last_launched'] = self._now()
        lib_file.write_text(json.dumps(entry, indent=2))

        lib = self._load_library()
        if lib_id in lib:
            lib[lib_id]['launch_count'] = entry['launch_count']
            lib[lib_id]['last_launched'] = entry['last_launched']
            self._save_library(lib)

        return wid, None

    def library_update(self, lib_id, title=None, description=None, category=None, data=None):
        """Edit a saved library widget."""
        lib_file = LIBRARY_DIR / f'{lib_id}.json'
        if not lib_file.exists():
            return False
        entry = json.loads(lib_file.read_text())
        if title:       entry['title'] = title
        if description is not None: entry['description'] = description
        if category:    entry['category'] = category
        if data:        entry['data'].update(data)
        entry['updated_at'] = self._now()
        lib_file.write_text(json.dumps(entry, indent=2))

        lib = self._load_library()
        if lib_id in lib:
            for k in ('title', 'description', 'category', 'updated_at'):
                lib[lib_id][k] = entry[k]
            self._save_library(lib)
        return True

    def library_delete(self, lib_id):
        """Remove a widget from the library."""
        lib_file = LIBRARY_DIR / f'{lib_id}.json'
        if lib_file.exists():
            lib_file.unlink()
        lib = self._load_library()
        if lib_id in lib:
            del lib[lib_id]
            self._save_library(lib)
        return True

    def library_list(self, category=None):
        """List all saved library widgets, optionally filtered by category."""
        lib = self._load_library()
        items = list(lib.values())
        if category:
            items = [i for i in items if i.get('category', '').lower() == category.lower()]
        return sorted(items, key=lambda x: x.get('updated_at', ''), reverse=True)

    def library_get(self, lib_id):
        """Get full library widget data."""
        lib_file = LIBRARY_DIR / f'{lib_id}.json'
        if lib_file.exists():
            return json.loads(lib_file.read_text())
        return None


# === CLI ===
def main():
    parser = argparse.ArgumentParser(description='Kali Widget Manager')
    parser.add_argument('--spawn', metavar='TYPE', help='Spawn a widget (html|timer|live_output|code|chart)')
    parser.add_argument('--title', default='Widget', help='Widget title')
    parser.add_argument('--seconds', type=int, help='Timer: duration in seconds')
    parser.add_argument('--mode', default='countdown', help='Timer: countdown or stopwatch')
    parser.add_argument('--html', metavar='HTML', help='HTML widget: inline HTML string')
    parser.add_argument('--file', metavar='PATH', help='HTML widget: read HTML from file')
    parser.add_argument('--code', metavar='CODE', help='Code widget: code string')
    parser.add_argument('--lang', default='python', help='Code widget: language')
    parser.add_argument('--task-id', metavar='ID', help='live_output widget: task ID')
    parser.add_argument('--command', metavar='CMD', help='live_output widget: command label')
    parser.add_argument('--update', metavar='WIDGET_ID', help='Update a widget')
    parser.add_argument('--close', metavar='WIDGET_ID', help='Close a widget')
    parser.add_argument('--close-all', action='store_true', help='Close all widgets')
    parser.add_argument('--list', action='store_true', help='List active widgets')
    # Library
    parser.add_argument('--save', metavar='TYPE', help='Save a widget to the library')
    parser.add_argument('--description', default='', help='Library widget description')
    parser.add_argument('--category', default='General', help='Library widget category')
    parser.add_argument('--lib-launch', metavar='LIB_ID', help='Launch a saved library widget')
    parser.add_argument('--lib-delete', metavar='LIB_ID', help='Delete a library widget')
    parser.add_argument('--lib-list', action='store_true', help='List library widgets')
    parser.add_argument('--lib-id', metavar='LIB_ID', help='Library widget ID (for updates)')

    args = parser.parse_args()
    wm = WidgetManager()

    if args.spawn:
        data = {}
        wtype = args.spawn

        if wtype == 'timer':
            data = {'seconds': args.seconds or 300, 'mode': args.mode, 'label': args.title}
        elif wtype == 'html':
            if args.file:
                data = {'html': Path(args.file).read_text()}
            elif args.html:
                data = {'html': args.html}
            else:
                print('❌ --html or --file required for html widget')
                sys.exit(1)
        elif wtype == 'code':
            data = {'code': args.code or '', 'lang': args.lang, 'runnable': True}
        elif wtype == 'live_output':
            if not args.command:
                print('❌ --command required for live_output widget')
                sys.exit(1)
            wid = wm.launch_command(args.command, title=args.title)
            print(f'✅ Widget spawned: {wid}')
            sys.exit(0)
        else:
            print(f'❌ Unknown widget type: {wtype}')
            sys.exit(1)

        wid = wm.spawn(wtype, title=args.title, data=data)
        print(f'✅ Widget spawned: {wid}')

    elif args.close:
        wm.close(args.close)
        print(f'✅ Widget closed: {args.close}')

    elif args.close_all:
        wm.close_all()
        print('✅ All widgets closed')

    elif args.list:
        widgets = wm.list_active()
        if not widgets:
            print('No active widgets.')
        for w in widgets:
            print(f"  [{w['type']:12s}] {w['id']}  {w['title']}")

    elif args.save:
        # Same data-building logic as --spawn
        data = {}
        wtype = args.save
        if wtype == 'timer':
            data = {'seconds': args.seconds or 300, 'mode': args.mode, 'label': args.title}
        elif wtype == 'html':
            if args.file:
                data = {'html': Path(args.file).read_text()}
            elif args.html:
                data = {'html': args.html}
            else:
                print('❌ --html or --file required'); sys.exit(1)
        elif wtype == 'code':
            data = {'code': args.code or '', 'lang': args.lang, 'runnable': True}
        elif wtype == 'live_output':
            if not args.command:
                print('❌ --command required'); sys.exit(1)
            data = {'command': args.command}
        else:
            print(f'❌ Unknown type: {wtype}'); sys.exit(1)
        lib_id = wm.library_save(wtype, args.title, data,
                                  category=args.category, description=args.description)
        print(f'✅ Saved to library: {lib_id}')

    elif args.lib_launch:
        wid, err = wm.library_launch(args.lib_launch)
        if err:
            print(f'❌ {err}')
        else:
            print(f'✅ Launched: {wid}')

    elif args.lib_delete:
        wm.library_delete(args.lib_delete)
        print(f'✅ Deleted from library: {args.lib_delete}')

    elif args.lib_list:
        items = wm.library_list()
        if not items:
            print('Library is empty.')
        for w in items:
            print(f"  [{w['category']:12s}] [{w['type']:12s}] {w['id']}  {w['title']}  (launched {w['launch_count']}x)")

    else:
        parser.print_help()


if __name__ == '__main__':
    main()
