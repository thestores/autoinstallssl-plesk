#!/usr/bin/env python3
"""i18n-check.py CORE_LOCALES_DIR  - compares plib/lang/<code>.php with the code.

Every text handed to Modules_Autoinstallssl_Text::t() or to a template's $tr() must have a translation, here or
in the shared core's file; every translation here must belong to a text that is still in the code; a
translation keeps the {placeholders} of its text. Texts are found as the quoted strings inside such a call,
so a text chosen with ?: inside the call is found too.
"""
import glob, io, os, re, sys

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..')
STRING = r"'((?:[^'\\]|\\.)*)'"


def unquote(text):
    return text.replace("\\'", "'").replace('\\\\', '\\')


def pairs(path):
    out = {}
    for key, value in re.findall(r"^\s*" + STRING + r"\s*=>\s*" + STRING + r",\s*$", io.open(path, encoding='utf-8').read(), re.M):
        out[unquote(key)] = unquote(value)
    return out


def calls(source):
    """the quoted strings inside each ...Text::t( / $tr( call, up to its closing bracket; array keys left out"""
    found = set()
    for start in re.finditer(r"(?:Modules_Autoinstallssl_Text::t|\$tr)\(", source):
        depth, i, begin = 1, start.end(), start.end()
        while i < len(source) and depth > 0:
            c = source[i]
            if c == "'":
                m = re.compile(STRING).match(source, i)
                i = m.end()
                continue
            depth += (c == '(') - (c == ')')
            i += 1
        inside = source[begin:i - 1]
        inside = re.sub(r",\s*\[.*$", '', inside, flags=re.S)  # the values of the placeholders
        for text in re.findall(STRING, inside):
            found.add(unquote(text))
    return found


used = set()
for path in glob.glob(os.path.join(ROOT, 'plib', '**', '*.php'), recursive=True) + glob.glob(os.path.join(ROOT, 'plib', '**', '*.phtml'), recursive=True):
    if os.sep + 'lang' + os.sep in path or os.path.basename(path).startswith('dev-') or os.path.basename(path) == 'Text.php':
        continue
    used |= calls(io.open(path, encoding='utf-8').read())
used = {t for t in used if not re.fullmatch(r'[a-z]{2,8}', t) or t in ('on', 'off')}  # 'hsts', 'redirect': values, not texts

failed = 0
files = glob.glob(os.path.join(ROOT, 'plib', 'lang', '*.php'))
for path in files:
    code = os.path.basename(path)[:-4]
    own = pairs(path)
    core_file = os.path.join(sys.argv[1], code + '.php') if len(sys.argv) > 1 else ''
    core = pairs(core_file) if core_file and os.path.isfile(core_file) else {}
    for text in sorted(used):
        if text not in own and text not in core:
            print('%s: no translation: %s' % (code, text)); failed += 1
    for text, translated in sorted(own.items()):
        if text not in used:
            print('%s: translation of a text that is gone: %s' % (code, text)); failed += 1
        if text in core:
            print('%s: the shared file has this text already: %s' % (code, text)); failed += 1
        if sorted(re.findall(r'\{[a-z]+\}', text)) != sorted(re.findall(r'\{[a-z]+\}', translated)):
            print('%s: other placeholders: %s' % (code, text)); failed += 1
print('i18n %s (%d texts, %d language file(s))' % ('FAILED' if failed else 'OK', len(used), len(files)))
sys.exit(1 if failed else 0)
