#!/usr/bin/env python3
"""Build the synthetic "rpg_industry" test design (issue #30).

Placeholder artwork only: flat, labelled vector shapes generated here, for tests and as a template.
The commissioned v4 artwork (five machines, five 2172x724 worlds) is imported separately through
the Game Design Studio; this package carries the same declarative structure so every rule can be
tested without it.

usage: python3 build_rpg_industry.py   (writes ./rpg_industry/)
"""
import json, os, shutil

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, 'rpg_industry')
FW, FH, FRAMES = 160, 120, 4
MACHINES = {
    'excavator': ('#f2b632', 'Excavator', 'Bagger'),
    'plate': ('#9aa5b1', 'Vibratory plate', 'Rüttelplatte'),
    'forklift': ('#e8772e', 'Mini forklift', 'Mini-Stapler'),
    'press': ('#5b7db1', 'Deep-drawing press', 'Tiefziehpresse'),
    'switchbox': ('#7c8b5a', 'Switch box', 'Elektroschaltkasten'),
}
STATES = {'idle': '#ffffff', 'action': '#ff5a4f', 'reaction': '#ffb347', 'tamed': '#5fd068', 'companion': '#5fd068'}
WORLDS = [('village', '#9fd3e8', '#6aa84f'), ('site', '#bfe0f0', '#c49a6c'), ('city', '#a9c4de', '#8e8e8e'),
          ('steelworks', '#5d5d6e', '#3e3e46'), ('motorway', '#cde7f5', '#7a9a5a')]
STAGES = [('beginner', 0, '#f5d300'), ('advanced', 3, '#ff8c1a'), ('expert', 6, '#1f9d55')]
HERO = ['idle', 'run', 'windup', 'throw', 'recovery', 'celebrate']


def strip(body_fn, fw=FW, fh=FH, frames=FRAMES):
    """An SVG strip of frames side by side, transparent background."""
    parts = []
    for f in range(frames):
        parts.append('<g transform="translate(%d,0)">%s</g>' % (f * fw, body_fn(f)))
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">%s</svg>'
            % (fw * frames, fh, fw * frames, fh, ''.join(parts)))


def machine_body(color, accent, label):
    def body(f):
        bob = (f % 2) * 4
        return ('<rect x="20" y="%d" width="110" height="60" rx="8" fill="%s" stroke="#222" stroke-width="3"/>'
                '<circle cx="45" cy="108" r="10" fill="#333"/><circle cx="105" cy="108" r="10" fill="#333"/>'
                '<rect x="95" y="%d" width="30" height="14" fill="%s"/>'
                '<text x="75" y="%d" font-size="13" text-anchor="middle" font-family="sans-serif">%s %d</text>'
                % (36 - bob, color, 28 - bob + f * 2, accent, 70 - bob, label, f + 1))
    return body


def hero_body(state):
    def body(f):
        lean = {'run': 6, 'windup': -6, 'throw': 10, 'recovery': 3, 'celebrate': 0}.get(state, 0) * (1 if f % 2 else 0.5)
        jump = 10 if state == 'celebrate' and f % 2 else 0
        return ('<circle cx="%d" cy="%d" r="14" fill="#f1c27d" stroke="#222" stroke-width="2"/>'
                '<rect x="%d" y="%d" width="28" height="50" rx="6" fill="#2f6db5" stroke="#222" stroke-width="2"/>'
                '<rect x="%d" y="%d" width="10" height="34" fill="#333"/><rect x="%d" y="%d" width="10" height="34" fill="#333"/>'
                % (48 + lean, 24 - jump, 34 + lean, 40 - jump, 34, 90 - jump, 52, 90 - jump))
    return body


def world(name, sky, ground):
    w, h, horizon = 2172, 724, 500
    shapes = []
    # Periodic props: their period divides the width, so the left and right edges meet exactly.
    period = 362
    for i in range(w // period):
        x = i * period + 60
        shapes.append('<rect x="%d" y="%d" width="120" height="%d" fill="#ffffff" opacity="0.35"/>'
                      % (x, horizon - 140 - (i % 2) * 40, 140 + (i % 2) * 40))
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">'
            '<rect width="%d" height="%d" fill="%s"/>%s'
            '<rect y="%d" width="%d" height="%d" fill="%s"/>'
            '<text x="40" y="60" font-size="40" font-family="sans-serif" fill="#222">%s (placeholder)</text></svg>'
            % (w, h, w, h, w, horizon, sky, ''.join(shapes), horizon, w, h - horizon, ground, name))


def join(left, right):
    """The section between two worlds: its left edge continues the one, its right edge the other."""
    w, h, horizon = 724, 724, 500
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d"><defs>'
            '<linearGradient id="s"><stop offset="0.02" stop-color="%s"/><stop offset="0.98" stop-color="%s"/></linearGradient>'
            '<linearGradient id="g"><stop offset="0.02" stop-color="%s"/><stop offset="0.98" stop-color="%s"/></linearGradient></defs>'
            '<rect width="%d" height="%d" fill="url(#s)"/><rect y="%d" width="%d" height="%d" fill="url(#g)"/>'
            '<text x="40" y="60" font-size="40" font-family="sans-serif" fill="#222">%s - %s (placeholder)</text></svg>'
            % (w, h, w, h, left[1], right[1], left[2], right[2], w, horizon, horizon, w, h - horizon, left[0], right[0]))


def tool_body(f):
    """The thrown tool, turning."""
    return ('<g transform="rotate(%d 32 32)"><rect x="28" y="14" width="8" height="36" rx="3" fill="#8a5a2b"/>'
            '<rect x="18" y="12" width="28" height="12" rx="3" fill="#59636e"/></g>' % (f * 90))


def gear(color):
    return ('<svg xmlns="http://www.w3.org/2000/svg" width="96" height="128" viewBox="0 0 96 128">'
            '<path d="M30 14 h36 v10 h-36z" fill="%s" stroke="#222" stroke-width="2"/>'
            '<rect x="34" y="42" width="28" height="30" fill="%s" opacity="0.85"/></svg>' % (color, color))


def main():
    if os.path.isdir(OUT):
        shutil.rmtree(OUT)
    os.makedirs(os.path.join(OUT, 'assets'))
    os.makedirs(os.path.join(OUT, 'preview'))
    slots = {}
    machines = []
    for mid, (color, en, de) in MACHINES.items():
        seqs = {}
        for state, accent in STATES.items():
            key = '%s_%s' % (mid, state)
            path = 'assets/%s.svg' % key
            open(os.path.join(OUT, path), 'w').write(strip(machine_body(color, accent, state)))
            slots[key] = path
            seqs[state] = {'asset': key, 'frames': FRAMES, 'fps': 8, 'frameWidth': FW, 'frameHeight': FH,
                           'anchorY': 1.0, 'facing': 'right' if state in ('tamed', 'companion') else 'left',
                           'loop': state not in ('reaction',)}
        machines.append({'id': mid, 'role': 'enemy', 'name': {'en': en, 'de': de}, 'sequences': seqs})
    machines[3]['role'] = 'boss'
    hero = {}
    for state in HERO:
        key = 'hero_%s' % state
        path = 'assets/%s.svg' % key
        open(os.path.join(OUT, path), 'w').write(strip(hero_body(state), 96, 128, 4))
        slots[key] = path
        hero[state] = {'asset': key, 'frames': 4, 'fps': 10, 'frameWidth': 96, 'frameHeight': 128,
                       'anchorY': 1.0, 'facing': 'right', 'loop': state in ('idle', 'run')}
    slots['hero_tool'] = 'assets/hero_tool.svg'
    open(os.path.join(OUT, slots['hero_tool']), 'w').write(strip(tool_body, 64, 64, 4))
    projectile = {'asset': 'hero_tool', 'frames': 4, 'fps': 10, 'frameWidth': 64, 'frameHeight': 64,
                  'anchorY': 1.0, 'facing': 'right', 'loop': True}
    worlds = []
    lines = {'horizon': round(500 / 724, 4), 'ground': round(620 / 724, 4)}
    for i, (name, sky, ground) in enumerate(WORLDS):
        key = 'world_%s' % name
        path = 'assets/%s.svg' % key
        open(os.path.join(OUT, path), 'w').write(world(name, sky, ground))
        slots[key] = path
        worlds.append({'id': name, 'asset': key, 'tileWidth': 2172, 'tileHeight': 724, **lines})
        # The way into this world, from the one before; the first one follows the last.
        enter = 'enter_%s' % name
        slots[enter] = 'assets/%s.svg' % enter
        open(os.path.join(OUT, slots[enter]), 'w').write(join(WORLDS[i - 1], (name, sky, ground)))
        worlds[-1]['enter'] = {'asset': enter, 'tileWidth': 724, 'tileHeight': 724, **lines}
    stages = []
    for sid, minsolved, color in STAGES:
        key = 'gear_%s' % sid
        path = 'assets/%s.svg' % key
        open(os.path.join(OUT, path), 'w').write(gear(color))
        slots[key] = path
        stages.append({'id': sid, 'minsolved': minsolved, 'asset': key})
    open(os.path.join(OUT, 'preview', 'thumbnail.svg'), 'w').write(world('site', '#bfe0f0', '#c49a6c'))
    mechanics = {
        'mode': 'rpg', 'version': 2,
        'encounters': {'machines': machines, 'order': list(MACHINES)},
        'companions': {'limit': 5},
        'hero': {'sequences': hero, 'projectile': projectile},
        'stages': stages,
        'worlds': worlds,
    }
    manifest = {
        'packageid': 'rpg_industry', 'name': 'Industriewelt (Platzhalter)', 'slug': 'rpg_industry',
        'displayname': 'Industriewelt (Platzhalter)', 'version': 1, 'versioncode': 1, 'modecomponent': 'stackmathgamemode_rpg', 'designslug': 'rpg_industry',
        'origin': 'test-fixture', 'author': 'Generated placeholder artwork (tests/fixtures/designs)',
        'license': 'GPL-3.0-or-later', 'thumbnail': 'preview/thumbnail.svg',
        'description': 'Synthetic placeholder for issue #30: five machines, companions, worlds and gear stages.',
        'assetslots': slots, 'narrativefile': 'narrative.json', 'uifile': 'ui.json', 'mechanicsfile': 'mechanics.json',
    }
    narrative = {
        "world_enter": {
            "de": [
                "Wilde Maschinen versperren den Weg. Löse die Aufgaben, um sie zu zähmen."
            ],
            "en": [
                "Wild machines block the way. Solve the tasks to tame them."
            ]
        },
        "victory": {
            "de": [
                "Gezähmt! Die Maschine schließt sich dir an."
            ],
            "en": [
                "Tamed! The machine joins you."
            ]
        },
        "defeat": {
            "de": [
                "Noch nicht – versuche es noch einmal."
            ],
            "en": [
                "Not yet – try again."
            ]
        }
    }
    for name, data in (('manifest.json', manifest), ('mechanics.json', mechanics), ('narrative.json', narrative),
                       ('ui.json', {'layout': 'rpg', 'theme': 'industry'})):
        open(os.path.join(OUT, name), 'w').write(json.dumps(data, indent=2, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
