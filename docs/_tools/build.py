#!/usr/bin/env python3
"""Converte docs/*.md e docs/api/*.md em docs/_site/index.html (sem dependências).

Uso: python3 docs/_tools/build.py [pasta-docs] [pasta-saida]

Dialeto do .md (ver docs/README.md): front matter (id, titulo, grupo, menu, metodo,
caminho, extra), ## / ### , listas, tabelas, **negrito**, *itálico*, `código`,
[[GET]] (selo de método), {{figura nome}} e blocos :::meta :::aviso :::exemplo
:::glossario :::codigo Título | status | err.
"""
import base64
import html
import re
import sys
from pathlib import Path

ROOT = Path(sys.argv[1] if len(sys.argv) > 1 else Path(__file__).resolve().parent.parent)
OUT = Path(sys.argv[2] if len(sys.argv) > 2 else ROOT / '_site')
esc = html.escape


def inline(s):
    codes = []

    def keep(m):
        codes.append('<code>' + esc(m.group(1), quote=False) + '</code>')
        return '\0%d\0' % (len(codes) - 1)

    s = re.sub(r'`([^`]+)`', keep, s)
    s = esc(s, quote=False)
    s = re.sub(r'\[\[(\w+)\]\]', lambda m: '<span class="m %s">%s</span>' % (m.group(1).lower(), m.group(1)), s)
    s = re.sub(r'\[([^\]]+)\]\(([^)]+)\)', r'<a href="\2">\1</a>', s)
    s = re.sub(r'\*\*(.+?)\*\*', r'<b>\1</b>', s)
    s = re.sub(r'(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])', r'<i>\1</i>', s)
    return re.sub('\0(\\d+)\0', lambda m: codes[int(m.group(1))], s)


def front(text):
    meta = {}
    m = re.match(r'---\n(.*?)\n---\n', text, re.S)
    if not m:
        return meta, text
    for line in m.group(1).splitlines():
        k, _, v = line.partition(':')
        meta[k.strip()] = v.strip()
    return meta, text[m.end():]


def highlight(code, shell):
    pat = r"(#[^\n]*)|('(?:[^'\\]|\\.)*')|(\"(?:[^\"\\]|\\.)*\")" if shell else \
        r'(//[^\n]*)|("(?:[^"\\]|\\.)*")(\s*:)?|(-?\b\d+(?:\.\d+)?\b)'
    out, pos = [], 0
    for m in re.finditer(pat, code, re.S):
        out.append(esc(code[pos:m.start()], quote=False))
        if m.group(1):
            out.append('<span class="cc">%s</span>' % esc(m.group(1), quote=False))
        elif shell:
            out.append('<span class="cs">%s</span>' % esc(m.group(0), quote=False))
        elif m.group(2):
            cls = 'ck' if m.group(3) else 'cs'
            out.append('<span class="%s">%s</span>%s' % (cls, esc(m.group(2), quote=False), m.group(3) or ''))
        else:
            out.append('<span class="cn">%s</span>' % m.group(4))
        pos = m.end()
    out.append(esc(code[pos:], quote=False))
    return ''.join(out)


def table(lines, cls):
    rows = [[c.strip() for c in re.split(r'(?<!\\)\|', l.strip().strip('|'))] for l in lines]
    head, body = rows[0], rows[2:]
    h = '<table%s>\n  <tr>%s</tr>\n' % (' class="%s"' % cls if cls else '', ''.join('<th>%s</th>' % inline(c) for c in head))
    for r in body:
        tds = []
        for i, c in enumerate(r):
            c = c.replace('\\|', '|')
            k = head[i].lower() if i < len(head) else ''
            attr = ''
            if k == 'tipo':
                attr = ' class="type"'
            elif k.startswith('obrig'):
                attr = ' class="req"' if c.lower() == 'sim' else ' class="opt"'
            tds.append('<td%s>%s</td>' % (attr, inline(c)))
        h += '  <tr>%s</tr>\n' % ''.join(tds)
    return h + '</table>'


def blocks(body, params):
    """Retorna (html da esquerda, [html dos painéis], [(id, h2)])."""
    left, panels, heads = [], [], []
    lines = body.split('\n')
    i = 0
    while i < len(lines):
        ln = lines[i]
        if not ln.strip():
            i += 1
        elif ln.startswith(':::'):
            name, _, arg = ln[3:].partition(' ')
            j = i + 1
            while lines[j] != ':::':
                j += 1
            inner = lines[i + 1:j]
            i = j + 1
            if name == 'codigo':
                parts = [p.strip() for p in arg.split('|')]
                st = ''
                if len(parts) > 1:
                    err = len(parts) > 2 and parts[2] == 'err'
                    st = '<span%s>%s</span>' % (' class="st err"' if err else ' class="st"' if parts[1] != 'curl' else '', esc(parts[1]))
                code = highlight('\n'.join(inner), len(parts) == 1 or parts[1] == 'curl')
                panels.append('<div class="panel"><div class="ph"><span>%s</span>%s</div>\n<pre>%s</pre></div>' % (inline(parts[0]), st, code))
            elif name == 'meta':
                left.append('<p class="meta">%s</p>' % inline(' '.join(inner)))
            elif name == 'aviso':
                left.append('<div class="warn">%s</div>' % inline(' '.join(inner)))
            elif name == 'exemplo':
                sub = blocks('\n'.join(inner), False)[0]
                sub = sub.replace('<p>', '<p style="margin:8px 0 4px">', 1)
                k = sub.rfind('<p>')
                if k > sub.find('<p style'):
                    sub = sub[:k] + '<p style="margin:8px 0 0">' + sub[k + 3:]
                left.append('<div class="example">\n  <span class="tag">Exemplo</span>\n%s\n</div>' % sub)
            elif name == 'glossario':
                rows = ''.join('  <tr><th>%s</th><td>%s</td></tr>\n' % (inline(a), inline(b)) for a, b in
                               (re.match(r'\*\*(.+?)\*\*:\s*(.*)', x).groups() for x in inner if x.strip()))
                left.append('<table class="gloss">\n%s</table>' % rows)
        elif ln.startswith('{{figura '):
            left.append((ROOT / 'figuras' / (ln[8:-2].strip() + '.html')).read_text(encoding='utf8').strip())
            i += 1
        elif ln.startswith('## ') or ln.startswith('### '):
            lvl = 2 if ln.startswith('## ') else 3
            t = ln[lvl + 1:]
            m = re.match(r'(.*?)\s*\{#([\w-]+)\}$', t)
            hid = ''
            if m:
                t, hid = m.group(1), m.group(2)
                heads.append((hid, t))
            left.append('<h%d%s>%s</h%d>' % (lvl, ' id="%s"' % hid if hid else '', inline(t), lvl))
            i += 1
        elif ln.startswith('|'):
            j = i
            while j < len(lines) and lines[j].startswith('|'):
                j += 1
            left.append(table(lines[i:j], 'params' if params else ''))
            i = j
        elif ln.startswith('- '):
            j = i
            while j < len(lines) and lines[j].startswith('- '):
                j += 1
            left.append('<ul>\n%s\n</ul>' % '\n'.join('  <li>%s</li>' % inline(x[2:]) for x in lines[i:j]))
            i = j
        else:
            j = i
            while j < len(lines) and lines[j].strip() and not re.match(r'(:::|\{\{|#|\||- )', lines[j]):
                j += 1
            if j == i:
                raise SystemExit('build.py: linha sem sintaxe suportada: %r' % lines[i])
            left.append('<p>%s</p>' % inline(' '.join(lines[i:j])))
            i = j
    return '\n'.join(left), panels, heads


def changelog(path):
    """CHANGELOG.md as one block per day (same rules as Service/Changelog.php: "## YYYY-MM-DD", "- " items)."""
    days, is_open = [], False
    for line in path.read_text(encoding='utf8').splitlines() if path.is_file() else []:
        m = re.match(r'^##\s+(\d{4}-\d{2}-\d{2})\s*$', line)
        if m:
            days.append((m.group(1), []))
            is_open = True
        elif re.match(r'^##(?!#)', line):
            is_open = False
        elif is_open and (m := re.match(r'^-\s+(.+?)\s*$', line)):
            days[-1][1].append(m.group(1))
    if not days:
        return ''
    return '<section class="changelog" id="changelog">\n  <h2>Changelog</h2>\n%s\n</section>\n' % '\n'.join(
        '  <div class="changelog__day">\n    <strong>%s</strong>\n    <ul>\n%s\n    </ul>\n  </div>' % (
            d, '\n'.join('      <li>%s</li>' % inline(i) for i in items)) for d, items in days)


def main():
    site = front('---\n' + (ROOT / 'site.txt').read_text(encoding='utf8') + '\n---\n')[0]
    files = sorted(ROOT.glob('[0-9]*.md')) + sorted((ROOT / 'api').glob('*.md'))
    side, main_html = [], []
    cur = None
    for f in files:
        meta, body = front(f.read_text(encoding='utf8'))
        is_api = f.parent.name == 'api'
        left, panels, heads = blocks(body, is_api)
        grupo = meta.get('grupo', '')
        if grupo != cur:
            sub = is_api and grupo != 'API'
            side.append('<div class="group"%s>%s</div>' % (' style="margin-top:10px"' if sub else '', esc(grupo)))
        cur = grupo
        if not is_api:
            for hid, t in heads:
                side.append('<a href="#%s">%s</a>' % (hid, inline(t)))
            if not main_html:
                root = Path(__file__).resolve().parents[2]
                icon = base64.b64encode((root / 'Assets/img/icon.png').read_bytes()).decode()
                version = re.search(r"'version'\s*=>\s*'([^']+)'", (root / 'Config/config.php').read_text(encoding='utf8')).group(1)
                main_html.append('<div class="content">\n<header>\n  <img class="logo" src="data:image/png;base64,%s" alt="">\n  <div>\n    <h1>%s</h1>\n    <div class="version">Versão %s</div>\n    <div class="date"><a href="%s" target="_blank" rel="noopener">%s</a></div>\n  </div>\n</header>\n' % (
                    icon, inline(meta['titulo']), esc(version), esc(site['subtitulo']), esc(site['subtitulo'])))
            main_html.append('<div class="prose">\n%s\n</div>\n' % left)
            continue
        if 'metodo' in meta:
            left = left.replace('<ul>', '<ul style="font-size:15px">')
        metodos = [m.strip() for m in meta.get('metodo', '').split('+') if m.strip()]
        badge = '<span class="m %s">%s</span> ' % (metodos[0].lower(), metodos[0]) if metodos else ''
        side.append('<a href="#%s">%s%s</a>' % (meta['id'], badge, inline(meta.get('menu', meta['titulo']))))
        path = ''
        if metodos:
            path = '\n    <div class="path">%s %s</div>' % (
                ' '.join('<span class="m %s">%s</span>' % (m.lower(), m) for m in metodos), esc(meta['caminho']))
            at = min([x for x in (left.find('<p class="meta">'), left.find('<h3')) if x >= 0] or [len(left)])
            left = left[:at] + path.strip() + '\n' + left[at:]
        right = '<div class="codecol"><div class="sticky">\n%s\n  </div></div>' % '\n'.join(panels) if panels else '<div></div>'
        main_html.append('<section class="endpoint%s" id="%s">\n  <div>\n    <h2>%s</h2>\n%s\n  </div>\n  %s\n</section>\n' % (
            ' ' + meta['extra'] if 'extra' in meta else '', meta['id'], inline(meta['titulo']), left, right))
    main_html.append(changelog(Path(__file__).resolve().parents[2] / 'CHANGELOG.md'))
    page = '''<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>%s</title>
<link rel="icon" type="image/png" href="data:image/png;base64,%s">
<style>
%s</style>
</head>
<body>
<div class="layout">

<aside class="sidebar" aria-label="Menu">
  <div class="brand">%s<small>%s</small></div>
  %s
</aside>

%s
<footer>%s</footer>
</div>
</div>
</body>
</html>
''' % (esc(site['titulo']), icon, (Path(__file__).parent / 'style.css').read_text(encoding='utf8'), esc(site['marca']),
       esc(site['submarca']), '\n  '.join(side), '\n'.join(main_html), esc(site['rodape'], quote=False))
    OUT.mkdir(parents=True, exist_ok=True)
    (OUT / 'index.html').write_text(page, encoding='utf8')
    (OUT / '.nojekyll').write_text('')
    print('ok', OUT / 'index.html', len(page))


main()
