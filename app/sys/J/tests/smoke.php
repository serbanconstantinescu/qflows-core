<?php
//CLD: 2026-10-11T22:30:47+03:00: renamed MiniJs -> J (namespace sys\J, files in app/sys/J; was app/sys/minijs/src, namespace MiniJs)

declare(strict_types=1);

/**
 * Dependency-free smoke tests:  php tests/smoke.php
 */

//loads the sys\J classes (the app's autoloader does it inside the app)
//CLD: 2026-10-20T22:45:00+03:00: and util\JSON (J's JSON text and JSON.parse)
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'sys\\J\\')) {
        $file = __DIR__ . '/../' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file))
            require $file;
    } elseif ($class === 'util\\JSON') {
        require __DIR__ . '/../../../util/JSON.php';
    }
});

use sys\J\Interpreter;
use sys\J\LimitExceeded;
use sys\J\Parser;
use sys\J\ScriptError;

$failures = 0;
$count = 0;

function check(string $name, mixed $expected, mixed $actual): void
{
    global $failures, $count;
    $count++;
    if ($expected !== $actual) {
        $failures++;
        echo "FAIL  $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    }
}

function js(string $code, array $ctx = [], array $opts = []): mixed
{
    $parsed = Parser::parse($code);
    if ($parsed->hasErrors()) {
        return 'PARSE: ' . $parsed->errors()[0]['message'];
    }
    try {
        return (new Interpreter($opts))->run($parsed, $ctx);
    } catch (ScriptError $e) {
        return 'ERR: ' . $e->getMessage();
    } catch (LimitExceeded $e) {
        return 'LIMIT';
    }
}

function errorsOf(string $code): array
{
    return array_map(fn ($d) => $d['message'], Parser::parse($code)->diagnostics);
}

// --- arithmetic & operators
check('add', 3, js('1 + 2'));
check('precedence', 7, js('1 + 2 * 3'));
check('pow right assoc', 512, js('2 ** 3 ** 2'));
check('division', 2.5, js('5 / 2'));
check('int division stays int', 2, js('6 / 3'));
check('modulo', -1, js('-7 % 3'));
check('string concat', '1a', js('1 + "a"'));
check('array concat', '1,23', js('[1,2] + 3'));
check('loose eq', true, js('"1" == 1'));
check('null == undefined', true, js('null == undefined'));
check('strict eq', false, js('"1" === 1'));
check('NaN', true, js('isNaN(0/0) && NaN !== NaN'));
check('bitwise', -1, js('~0'));
check('shift', 4294967295, js('-1 >>> 0'));
check('nullish', 5, js('null ?? 5'));
check('logical', 'b', js('"" || "b"'));
check('typeof undeclared', 'undefined', js('typeof nope'));
check('typeof fn', 'function', js('typeof (() => 1)'));
check('float format', '0.30000000000000004', js('String(0.1 + 0.2)'));
check('exp format', '1e+21', js('String(1e21)'));

// --- variables, scope, closures
check('let/const', 3, js('let a = 1; const b = 2; a + b'));
check('const reassign', "ERR: Uncaught TypeError: Assignment to constant variable 'b' (line 1, column 14)", js('const b = 2; b = 3;'));
check('var hoisting', 'undefined', js('function f() { return typeof x; var x = 1; } f()'));
check('closure counter', 3, js('function mk() { let n = 0; return () => ++n; } const c = mk(); c(); c(); c()'));
check('let per-iteration', '0,1,2', js('const fs = []; for (let i = 0; i < 3; i++) fs.push(() => i); fs.map(f => f()).join()'));
check('function hoisting', 42, js('return f(); function f() { return 42; }'));
check('default params', 15, js('const f = (a, b = 10) => a + b; f(5)'));
check('rest params', 3, js('function f(a, ...r) { return r.length; } f(1, 2, 3, 4)'));
check('recursion', 120, js('const fact = n => n <= 1 ? 1 : n * fact(n - 1); fact(5)'));
check('fn name inference', 'foo', js('const foo = () => 1; foo.name'));

// --- control flow
check('if/else', 'b', js('let x = 5; if (x > 10) "a"; else "b"'));
check('while/break', 5, js('let i = 0; while (true) { if (++i === 5) break; } i'));
check('continue', 25, js('let s = 0; for (let i = 0; i < 10; i++) { if (i % 2 === 0) continue; s += i; } s'));
check('do-while', 1, js('let i = 0; do { i++; } while (false); i'));
check('for-of', 6, js('let s = 0; for (const v of [1, 2, 3]) s += v; s'));
check('for-of string', 'c-b-a', js('let r = []; for (const ch of "abc") r.unshift(ch); r.join("-")'));
check('for-in', 'a,b', js('const ks = []; for (const k in {a: 1, b: 2}) ks.push(k); ks.join()'));
check('switch fallthrough', 'bc', js('let r = ""; switch (2) { case 1: r += "a"; case 2: r += "b"; case 3: r += "c"; break; default: r += "d"; } r'));
check('switch default', 'd', js('let r = ""; switch (9) { case 1: r = "a"; break; default: r = "d"; } r'));
check('try/catch', 'boom', js('try { throw Error("boom"); } catch (e) { e.message }'));
check('catch runtime error', 'TypeError', js('try { null.x; } catch (e) { e.name }'));
check('finally overrides', 2, js('function f() { try { return 1; } finally { return 2; } } f()'));
check('finally runs', 'ab', js('let s = ""; try { s += "a"; } finally { s += "b"; } s'));
check('uncaught', 'ERR: Uncaught Error: nope (line 1, column 1)', js('throw Error("nope")'));
check('throw primitive', 'ERR: Uncaught 42 (line 1, column 1)', js('throw 42'));

// --- objects & arrays
check('object literal', ['a' => 1, 'b' => ['c' => 2]], js('({a: 1, b: {c: 2}})'));
check('shorthand + computed', ['x' => 1, 'k2' => 2], js('const x = 1; ({x, ["k" + 2]: 2})'));
check('spread', [1, 2, 3, 4], js('const a = [2, 3]; [1, ...a, 4]'));
check('object spread', ['a' => 1, 'b' => 3], js('const o = {a: 1, b: 2}; ({...o, b: 3})'));
check('method shorthand', 6, js('const o = { dbl(x) { return x * 2; } }; o.dbl(3)'));
check('optional chaining', null, js('const o = {}; o.a?.b.c'));
check('optional call', null, js('const o = {}; o.f?.()'));
check('reference semantics', 2, js('const a = []; const b = a; b.push(1, 2); a.length'));
check('array length set', [1, 2], js('const a = [1, 2, 3]; a.length = 2; a'));
check('array hole fill', 3, js('const a = []; a[2] = 1; a.length'));
check('delete', false, js('const o = {a: 1}; delete o.a; "a" in o'));
check('hasOwnProperty', true, js('({a: 1}).hasOwnProperty("a")'));

// --- builtins
check('map/filter/reduce', 20, js('[1, 2, 3, 4].map(x => x * 2).filter(x => x > 2).reduce((a, b) => a + b, 0) + 2'));
check('find', 3, js('[1, 3, 5].find(x => x > 2)'));
check('sort numeric', [1, 2, 10], js('[10, 2, 1].sort((a, b) => a - b)'));
check('sort default (string)', [1, 10, 2], js('[10, 2, 1].sort()'));
check('splice', [[2, 3], [1, 'x', 4]], js('const a = [1, 2, 3, 4]; const r = a.splice(1, 2, "x"); [r, a]'));
check('includes NaN', true, js('[NaN].includes(NaN)'));
check('flat', [1, 2, 3, [4]], js('[1, [2, [3, [4]]]].flat(2)'));
check('Object.keys/entries', [['a', 1], ['b', 2]], js('Object.entries({a: 1, b: 2})'));
check('Object.fromEntries', ['a' => 1], js('Object.fromEntries([["a", 1]])'));
check('string methods', 'HELLO-WORLD', js('"  hello world ".trim().split(" ").join("-").toUpperCase()'));
check('slice negative', 'lo', js('"hello".slice(-2)'));
check('unicode length', 5, js('"héllo".length'));
check('unicode trim', 'à', js('" à ".trim()'));
check('replaceAll', 'a+b+c', js('"a b c".replaceAll(" ", "+")'));
check('padStart', '007', js('"7".padStart(3, "0")'));
check('template', 'x=3!', js('const x = 3; `x=${x}!`'));
check('nested template', 'a-b', js('const t = "b"; `a-${`${t}`}`'));
check('toFixed', '3.14', js('(3.14159).toFixed(2)'));
check('parseInt', 255, js('parseInt("0xff")'));
check('parseFloat', 3.5, js('parseFloat("3.5kg")'));
check('Number()', 12, js('Number(" 12 ")'));
check('Math', 4, js('Math.max(1, Math.round(3.5), Math.floor(2.9))'));
check('JSON roundtrip', '{"a":[1,2,{"b":null}],"s":"é"}', js('JSON.stringify(JSON.parse(\'{"a":[1,2,{"b":null}],"s":"é"}\'))'));
check('JSON indent', "{\n  \"a\": 1\n}", js('JSON.stringify({a: 1, f: () => 1}, null, 2)'));
check('JSON circular', 'TypeError', js('const o = {}; o.self = o; try { JSON.stringify(o) } catch (e) { e.name }'));

// --- host interop
check('context values', 'Ada', js('user.name', ['user' => ['name' => 'Ada']]));
check('host function', 10, js('double(5)', ['double' => fn (int $x) => $x * 2]));
check('host callback', [2, 4], js('mapIt([1, 2], x => x * 2)', [
    'mapIt' => fn (array $xs, Closure $f) => array_map($f, $xs),
]));
check('host bindings are read-only', "ERR: Uncaught TypeError: Assignment to constant variable 'user' (line 1, column 1)", js('user = 1', ['user' => []]));
check('string callables are NOT callable', true, str_starts_with((string) js('typeof f', ['f' => 'system']), 'string'));
check('host exception becomes JS error', 'bad', js('try { f() } catch (e) { e.message }', [
    'f' => function () { throw new RuntimeException('bad'); },
]));
check('returns closures', 7, (function () {
    $fn = (new Interpreter())->run(Parser::parse('(a, b) => a + b'));
    return $fn(3, 4);
})());

// --- limits
check('step limit', 'LIMIT', js('while (true) {}', [], ['maxSteps' => 1000]));
check('step limit not catchable', 'LIMIT', js('try { while (true) {} } catch (e) { 1 }', [], ['maxSteps' => 1000]));
check('call depth', 'RangeError', js('function f() { return f(); } try { f() } catch (e) { e.name }'));
check('string bomb', 'RangeError', js('try { "x".repeat(1e9) } catch (e) { e.name }'));
check('array bomb', 'RangeError', js('try { const a = []; a[1e9] = 1 } catch (e) { e.name }'));

// --- forbidden syntax is reported, not silently accepted
check('class rejected', ['Classes are not allowed'], errorsOf('class A { m() {} }'));
check('import rejected', ['Imports are not allowed'], errorsOf('import x from "y";'));
check('export rejected', ['Exports are not allowed'], errorsOf('export function f() {}'));
check('new rejected', ["'new' is not allowed: call the function without it (Date(), Error('...'))"], errorsOf('const d = new Date();'));
check('this rejected', ["'this' is not supported"], errorsOf('this.x'));
check('syntax errors block execution', true, str_starts_with((string) js('let = ;'), 'PARSE'));

// --- tolerance: AST is still produced and recovery continues
$p = Parser::parse("const a = {x: 1, y: }\nconst b = a.\nfunction ok() { return 1 }");
check('tolerant: errors reported', true, count($p->diagnostics) >= 2);
check('tolerant: later statements parsed', 'FunctionDeclaration', $p->ast['body'][array_key_last($p->ast['body'])]['type']);
check('tolerant: incomplete member has empty property', '', $p->ast['body'][1]['declarations'][0]['init']['property']['name']);
check('diagnostic position', 1, $p->diagnostics[0]['line']);
check('unterminated string', ['Unterminated string literal'], errorsOf('const s = "abc'));
check('missing paren', true, in_array("Expected ')' but found '{'", errorsOf('if (x { y() }'), true));

// --- CLD: 2026-10-13T12:17:47+03:00: parse modes (Parser::parse option `mode`) and templates
$tpl = fn (string $src, array $o, array $ctx = []) => (function () use ($src, $o, $ctx) {
    $p = Parser::parse($src, $o);
    return $p->hasErrors() ? 'ERR ' . $p->errors()[0]['message'] : (new Interpreter())->run($p, $ctx);
})();
$ref = ['mode' => 'template', 'inner' => 'reference', 'whole' => true];
$m = ['mail' => ['subject' => 'Hi', 'to' => ['a', 'b'], 'h' => ['x-y' => 'z']], 'n' => 2];
check('template: text and parts', 'INVOICE-Hi-3', $tpl('INVOICE-{{ mail.subject }}-{{ n + 1 }}', ['mode' => 'template'], $m));
check('template: single part keeps its type', ['a', 'b'], $tpl(' {{ mail.to }} ', ['mode' => 'template'], $m));
check('template: lists as JSON, undefined as nothing', 'to=["a","b"]!', $tpl('to={{ mail.to }}{{ undefined }}!', ['mode' => 'template'], $m));
check('template: no parts', 'plain', $tpl('plain', ['mode' => 'template']));
check('template: }} in a string', 'a}}b', $tpl('{{ "a}}" + "b" }}', ['mode' => 'template']));
check('template: object literal', ['a' => 1], $tpl('{{ {a: 1} }}', ['mode' => 'template']));
check('template: unclosed', 'ERR `{{` is not closed with `}}`', $tpl('x {{ n', ['mode' => 'template']));
check('template: statement refused', 'ERR ' . Parser::EXPRESSION_ONLY, $tpl('{{ let a = 1 }}', ['mode' => 'template']));
check('reference: field', 'Hi', $tpl('{{ mail.subject }}', $ref, $m));
check('reference: index and key', ['b', 'z'], [$tpl('{{ mail.to[1] }}', $ref, $m), $tpl('{{ mail.h["x-y"] }}', $ref, $m)]);
check('reference: call refused', 'ERR ' . Parser::REFERENCE_ONLY, $tpl('{{ mail.subject.trim() }}', $ref, $m));
check('reference: computed key refused', 'ERR ' . Parser::REFERENCE_ONLY, $tpl('{{ mail.to[n] }}', $ref, $m));
check('reference: text around refused', true, str_starts_with((string) $tpl('Re: {{ mail.subject }}', $ref, $m), 'ERR Only one {{ }}'));
check('reference: plain text refused', true, str_starts_with((string) $tpl('mail.subject', $ref, $m), 'ERR Write the variable between'));
check('template diagnostics in the whole text', 7, Parser::parse('Hello {{ 1 + }}', ['mode' => 'template'])->diagnostics[0]['column'] > 6 ? 7 : 0);
check('expression mode', 3, js_mode('1 + 2', 'expression'));
check('reference mode', 'Hi', js_mode('mail.subject', 'reference', $m));

function js_mode(string $code, string $mode, array $ctx = []): mixed
{
    $p = Parser::parse($code, ['mode' => $mode]);
    return $p->hasErrors() ? 'ERR' : (new Interpreter())->run($p, $ctx);
}

// --- CLD: 2026-10-20T21:01:44+03:00: Date (local time = PHP's default timezone; results checked against node with TZ=Europe/Bucharest)
$tz = date_default_timezone_get();
date_default_timezone_set('Europe/Bucharest');
check('date: fields in local time', 'Tue Oct 20 2026 21:05:03 GMT+0300', js('Date(2026, 9, 20, 21, 5, 3).toString()'));
check('date: toISOString', '2026-10-20T18:05:03.007Z', js('Date(2026, 9, 20, 21, 5, 3, 7).toISOString()'));
check('date: from ms', '1969-12-31T23:59:59.999Z', js('Date(-1).toISOString()'));
check('date: extended years', '-000001-01-01T00:00:00.000Z', js('Date(-62198755200000).toISOString()'));
check('date: out of range', 'Invalid Date', js('String(Date(8.64e15 + 1))'));
check('date: date-only text is UTC', 1792454400000, js('Date.parse("2026-10-20")'));
check('date: date-time text is local', '2026-10-20T07:00:00.000Z', js('Date("2026-10-20T10:00").toISOString()'));
check('date: text with offset', '2026-10-20T08:00:00.123Z', js('Date("2026-10-20T10:00:00.123+02:00").toISOString()'));
check('date: other text forms', '2026-10-20T18:05:03.000Z', js('Date("Tue Oct 20 2026 21:05:03 GMT+0300").toISOString()'));
check('date: relative text refused', 'Invalid Date', js('Date("tomorrow").toString()'));
check('date: month overflow', 'Mon Feb 01 2027', js('Date(2026, 13, 1).toDateString()'));
check('date: two-digit year', 1999, js('Date(99, 0, 1).getFullYear()'));
check('date: DST gap', 'Sun Mar 29 2026 04:30:00 GMT+0300', js('Date(2026, 2, 29, 3, 30).toString()'));
check('date: DST overlap takes the earlier', 'Sun Oct 25 2026 03:30:00 GMT+0300', js('Date(2026, 9, 25, 3, 30).toString()'));
check('date: weekday, offset', [2, -180, -120], js('[Date(2026, 9, 20).getDay(), Date(2026, 9, 20).getTimezoneOffset(), Date(2026, 0, 20).getTimezoneOffset()]'));
check('date: UTC getters', 21, js('Date(2026, 9, 20).getUTCHours()'));
check('date: setters overflow', 'Tue Mar 03 2026', js('const d = Date(2026, 0, 31); d.setMonth(1); d.toDateString()'));
check('date: setter returns the time', 1772402400000, js('const d = Date(2026, 0, 31); d.setDate(d.getDate() + 30)'));
check('date: setUTCFullYear', '2000-02-29T22:00:00.000Z', js('const d = Date(2026, 0, 31); d.setUTCFullYear(2000, 1, 29); d.toISOString()'));
check('date: setFullYear on Invalid Date', 1577829600000, js('const d = Date(NaN); d.setFullYear(2020); d.getTime()'));
check('date: arithmetic and comparison', [86400000, true, false], js('[Date(2026, 9, 21) - Date(2026, 9, 20), Date(2026, 9, 21) > Date(2026, 9, 20), Date(0) == Date(0)]'));
check('date: + is text', 'Thu Jan 01 1970 02:00:00 GMT+02001', js('Date(0) + 1'));
check('date: typeof, copy', ['object', 5], js('[typeof Date(0), Date(Date(5)).getTime()]'));
check('date: JSON', '{"a":"1970-01-01T00:00:00.000Z","b":null}', js('JSON.stringify({ a: Date(0), b: Date(NaN) })'));
check('date: Date.UTC', [1792454400000, 886291200000], js('[Date.UTC(2026, 9, 20), Date.UTC(98, 1)]'));
check('date: locale forms (en-US)', '10/20/2026, 3:04:05 PM', js('Date(2026, 9, 20, 15, 4, 5).toLocaleString()'));
check('date: toISOString of Invalid Date', 'ERR: Uncaught RangeError: Invalid time value', preg_replace('/ \(line.*$/', '', (string) js('Date(NaN).toISOString()')));
check('date: Date.now', true, abs(js('Date.now()') - (int) (microtime(true) * 1000)) < 5000);
check('date: to PHP as ISO text', '1970-01-01T00:00:00.000Z', js('Date(0)'));
check('date: PHP DateTime in', 2026, js('d.getFullYear()', ['d' => new DateTimeImmutable('2026-10-20T10:00:00+03:00')]));
check('date: console.log', ['1970-01-01T00:00:00.000Z'], (function () { $vm = new Interpreter(); $vm->run(Parser::parse('console.log(Date(0))')); return $vm->getOutput(); })());
check('date: in a template', 'at 1970-01-01T00:00:00.000Z', js_mode_template('at {{ Date(0) }}'));
// CLD: 2026-10-20T21:40:00+03:00: every listed method (Builtins::METHODS) exists
$samples = ['object' => new \sys\J\Runtime\JsObject(), 'array' => new \sys\J\Runtime\JsArray(), 'string' => '', 'number' => 0, 'date' => new \sys\J\Runtime\JsDate(0.0), 'regexp' => new \sys\J\Runtime\JsRegExp('a')];
$missing = [];
foreach (\sys\J\Builtins::METHODS as $kind => $names) {
    foreach ($names as $name) {
        if ((new Interpreter())->getProperty($samples[$kind], $name) instanceof \sys\J\Runtime\Undefined) {
            $missing[] = "$kind.$name";
        }
    }
}
check('listed methods exist', [], $missing);
check('unlisted methods do not', true, js('"x".normalize') === null);

// --- CLD: 2026-10-20T22:10:00+03:00: regular expressions (results checked against node)
check('regex: test, exec', [true, ['12-34', '12', '34'], 2], js('const m = /(\\d+)-(\\d+)/.exec("x 12-34 y"); [/a+/g.test("caaat"), m, m.index]'));
check('regex: named groups', ['2026', '10'], js('const m = /(?<y>\\d{4})-(?<mo>\\d\\d)/.exec("on 2026-10"); [m.groups.y, m.groups.mo]'));
check('regex: match g, no match', [['1', '22', '333'], null], js('["a1b22c333".match(/\\d+/g), "abc".match(/x/g)]'));
check('regex: replace patterns', ['Smith, John', 'a[b|a|c|$]c', '20.10.2026'], js('["John Smith".replace(/(\\w+)\\s(\\w+)/, "$2, $1"), "abc".replace(/b/, "[$&|$`|$\'|$$]"), "2026-10-20".replace(/(?<y>\\d+)-(?<m>\\d+)-(?<d>\\d+)/, "$<d>.$<m>.$<y>")]'));
check('regex: replace with a function', 'a[1]b[3]c', js('"a-b-c".replace(/-/g, (m, i) => "[" + i + "]")'));
check('regex: empty matches', ['-a-b-c-', '-'], js('["abc".replace(/x*/g, "-"), "aaa".replace(/a*/, "-")]'));
check('regex: replaceAll needs g', 'TypeError', js('try { "a".replaceAll(/a/, "b"); } catch (e) { e.name }'));
check('regex: split', [['a', 'b', 'c'], ['a', '1', 'b', '2', 'c'], ['a', null, 'c'], []], js('["a, b ,c".split(/\\s*,\\s*/), "a1b2c".split(/(\\d)/), "abc".split(/(x)?b/), "".split(/a*/)]'));
check('regex: search, code point indexes', [4, -1, 7], js('["hello".search(/o/), "hello".search(/z/), "héllo wörld".match(/ö/).index]'));
check('regex: matchAll', ['1@0', '2@2'], js('[..."a1b2".matchAll(/[a-z](\\d)/g)].map(m => m[1] + "@" + m.index)'));
check('regex: exec loop, lastIndex', ['1:2', '2:3', '5:6', '6:7'], js('const r = /o/g; const out = []; let m; while ((m = r.exec("foo boo")) !== null) out.push(m.index + ":" + r.lastIndex); out'));
check('regex: sticky', [false, 0, true, 2], js('const r = /a/y; [r.test("ba"), r.lastIndex, (r.lastIndex = 1, r.test("ba")), r.lastIndex]'));
check('regex: flags, source, toString', ['gi', '/a/gi', 'a\\/b', '/(?:)/'], js('[/a/ig.flags, String(/a/ig), RegExp("a/b").source, String(RegExp(""))]'));
check('regex: $ is the end only, m, s, [^]', [false, true, false, true, true], js('[/^\\w+$/.test("abc\\n"), /^b$/m.test("a\\nb"), /a.c/.test("a\\nc"), /a.c/s.test("a\\nc"), /[^]/.test("\\n")]'));
check('regex: unicode', [true, true, true, true], js('[/\\u{1F600}/u.test("😀"), /^.$/u.test("😀"), /\\p{Lu}/u.test("É"), /é/i.test("É")]'));
check('regex: \\d \\w \\b are ASCII', [false, false, true, false, false], js('[/\\w/.test("é"), /\\d/.test("٣"), /\\bx/.test("éx"), /[\\w]/.test("é"), /[^\\W]/.test("é")]'));
check('regex: lookbehind, back references', ['42', true], js('[/(?<=\\$)\\d+/.exec("cost $42")[0], /(?<x>a)\\k<x>/.test("aa")]'));
check('regex: division still divides', [1, 1.5], js('let a = 6, g = 2; [10 / 2 / 5, a /2/ g]'));
check('regex: PCRE-only syntax refused', ["Invalid regular expression: Invalid group", "Invalid regular expression: Nothing to repeat", "Invalid regular expression: Invalid flags 'x'"],
    [errorsOf('/(?i)a/')[0], errorsOf('/(*LIMIT_MATCH=9)a/')[0], errorsOf('/a/x')[0]]);
check('regex: RegExp() bad pattern', 'SyntaxError', js('try { RegExp("("); } catch (e) { e.name }'));
check('regex: backtracking limit', 'LIMIT', js('/^(a+)+$/.test("a".repeat(30) + "b")'));
check('regex: in a {{ }} part', 'Hi ab!', js_template('Hi {{ s.replace(/"}}/g, "") }}!', ['s' => 'a"}}b']));
check('regex: in a ${ } part', 'xaby', js('`x${ "a}b".replace(/}/g, "") }y`'));
check('regex: to PHP, JSON', ['/a/g', '{}'], js('[/a/g, JSON.stringify(/a/)]'));
date_default_timezone_set($tz);

// --- CLD: 2026-10-20T22:45:00+03:00: JSON through util\JSON
check('json: any value at the top', [5, 'x', null, true], js('[JSON.parse("5"), JSON.parse(\'"x"\'), JSON.parse("null"), JSON.parse("true")]'));
check('json: {} stays an object, numeric keys too', ['object', false, false, 1], js('const a = JSON.parse("{}"), b = JSON.parse(\'{"0": 1}\'); [typeof a, Array.isArray(a), Array.isArray(b), b["0"]]'));
check('json: tolerant', ['x', 2], js('const o = JSON.parse("{a: \'x\', /* c */ b: [1, 2,],}"); [o.a, o.b.length]'));
check('json: errors are SyntaxErrors', 'SyntaxError', js('try { JSON.parse("{a: }"); } catch (e) { e.name }'));
check('json: stringify escapes as the app does', '{"s":"\\u003Cb\\u003E \\u0026 é/ü"}', js('JSON.stringify({ s: "<b> & é/ü" })'));
check('json: in {{ }} text', 'v={"a":"\\u0027x\\u0027"}', js_template('v={{ o }}', ['o' => ['a' => "'x'"]]));

function js_mode_template(string $code): mixed
{
    return (new Interpreter())->run(Parser::parse($code, ['mode' => 'template']));
}

function js_template(string $code, array $ctx): mixed
{
    return (new Interpreter())->run(Parser::parse($code, ['mode' => 'template']), $ctx);
}

// --- CLD: 2027-01-02T12:00:00+02:00: limits inside long native work: the script is stopped within its limits, not this process (a fatal error or a
// segmentation fault here fails the whole suite). $stops: how it ended, and whether that was in time and under memory_limit
$stops = function (string $code, array $opts = []): array {
    $opts += ['timeLimit' => 0.5];
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $t = microtime(true);
    try {
        $value = (new Interpreter($opts))->run(Parser::parse($code));
        $how = is_scalar($value) ? $value : get_debug_type($value);
    } catch (LimitExceeded $e) {
        $how = strtok($e->getMessage(), ' ') . ' limit';
    } catch (ScriptError $e) {
        $how = $e->getMessage();
    }
    $inTime = microtime(true) - $t < $opts['timeLimit'] + 0.5;
    $inMemory = memory_get_peak_usage() - $base < ($opts['maxMemory'] ?? 256 << 20) + (32 << 20);
    return [$how, $inTime, $inMemory];
};
$name = fn (string $code) => "try { $code; 'done' } catch (e) { e.name }";
$shared = 'let a = [1]; for (let i = 0; i < 40; i++) a = [a, a]; ';   // 41 small lists, 2^40 items once opened

check('limits: flat of a list in itself', ['RangeError', true, true], $stops($name('const a = [1, 2]; a.push(a, a); a.flat(60)'), ['timeLimit' => 10]));
check('limits: flat of a list in itself, nothing to collect', ['Time limit', true, true], $stops('const a = []; a.push(a, a); a.flat(60)'));
check('limits: flat(Infinity) of a list in itself', ['RangeError', true, true], $stops($name('const a = []; a.push(a); a.flat(Infinity)')));
check('limits: flat, memory', ['Memory limit', true, true], $stops('const a = [1, 2]; a.push(a, a); a.flat(60)', ['maxMemory' => 4 << 20, 'timeLimit' => 5]));
check('limits: JSON.stringify of shared lists', ['RangeError', true, true], $stops($name('let a = ["x".repeat(10000)]; for (let i = 0; i < 40; i++) a = [a, a]; JSON.stringify(a)'), ['timeLimit' => 10]));
check('limits: JSON.stringify, time', ['Time limit', true, true], $stops($shared . 'JSON.stringify(a)', ['timeLimit' => 0.1]));
check('limits: join of shared lists, time', ['Time limit', true, true], $stops($shared . 'a.join("")', ['timeLimit' => 0.1]));
check('limits: a shared list as text in an operator, time', ['Time limit', true, true], $stops($shared . 'a == "x"', ['timeLimit' => 0.1]));
check('limits: console.log of a wide list', ['RangeError', true, true], $stops($name('let a = Array(1000).fill("x".repeat(100)); a = Array(1000).fill(a); a = Array(1000).fill(a); console.log(a)'), ['timeLimit' => 10]));
check('limits: the result to PHP', ['Time limit', true, true], $stops($shared . 'a', ['timeLimit' => 0.1]));
check('limits: globals() to PHP', 'LIMIT', (function () use ($shared) {
    $vm = new Interpreter(['implicitGlobals' => true, 'timeLimit' => 0.1]);
    $vm->run(Parser::parse($shared . 'x = a; 1'));
    try {
        $vm->globals();
    } catch (LimitExceeded) {
        return 'LIMIT';
    }
})());

//deep nesting, in both directions; freed without a segmentation fault also when made of parts that are deep already
check('limits: nested too deeply, inside out', ['RangeError', true, true], $stops($name('let a = []; for (let i = 0; i < 200000; i++) a = [a]'), ['timeLimit' => 5]));
check('limits: nested too deeply, outside in', ['RangeError', true, true], $stops($name('let a = [], c = a; for (let i = 0; i < 200000; i++) { const n = []; c.push(n); c = n; }'), ['timeLimit' => 5]));
check('limits: nested too deeply, objects', ['RangeError', true, true], $stops($name('let a = {}; for (let i = 0; i < 200000; i++) a = {a}'), ['timeLimit' => 5]));
foreach (['(o.x = a, o)', '(l[0] = a, l)', '(l.push(a), l)', '(l.unshift(a), l)', '(l.splice(0, 0, a), l)', 'l.concat([a])', 'Array.of(a)', 'Object.assign(o, {a})', '({...{a}})',
    'Object.values({a})', '[1].map(() => a)', 'Array(1).fill(a)', 'Object.fromEntries([["a", a]])', '((...r) => r)(a)'] as $put) {
    check("limits: nested too deeply by $put", 'RangeError', js($name("let a = []; for (let i = 0; i < 11000; i++) { const o = {}, l = []; a = $put; }")));
}
check('limits: 9000 levels are fine', 9000, js('let a = []; for (let i = 1; i < 9000; i++) a = [a]; let n = 0; while (a) { n++; a = a[0]; } n'));
check('limits: lists that refer to each other are not deep', 'ok', js('const g = {rows: []}; for (let i = 0; i < 20000; i++) { const r = {i}; g.rows.push(r); r.group = g; } const s = []; for (let i = 0; i < 20000; i++) s[0] = s; "ok"'));
check('limits: deep parts put together are freed', ['ok', true, true], $stops('let top = [], c = top; for (let i = 0; i < 9000; i++) { const n = []; c.push([[[[[[[[[[[[[[[[[[[n]]]]]]]]]]]]]]]]]]]); c = n; } '
    . 'top = c = null; "ok"', ['timeLimit' => 10]));

//a built-in that is slow: one step each
check('limits: slow built-ins', ['Time limit', true, true], $stops('const a = Array(1000000).fill(1); let n = 0; for (let i = 0; i < 900; i++) n += a.indexOf(2)'));
check('limits: one slow built-in', ['Time limit', true, true], $stops('const s = "x".repeat(9000000); Array(1000000).fill(s + "a").indexOf(s + "b")'));
check('limits: slow sort', ['Time limit', true, true], $stops('const a = Array(1000).fill(1); Array(1000).fill(a).sort()', ['timeLimit' => 0.2]));
check('limits: slow JSON.parse', ['Time limit', true, true], $stops('JSON.parse("[" + "1,".repeat(4000000) + "1]")', ['timeLimit' => 0.3]));
check('limits: slow global regular expression', ['Time limit', true, true], $stops('("a".repeat(15) + "b").repeat(20000).match(/(?:a+)+$|a/g).length'));
check('limits: too many matches, memory', ['Memory limit', true, true], $stops('"a".repeat(3000000).match(/a/g)', ['timeLimit' => 20, 'maxMemory' => 32 << 20]));

//large texts and lists, refused before they are built
check('limits: a large join', ['RangeError', true, true], $stops($name('Array(1000).fill("x".repeat(1000000)).join("")'), ['timeLimit' => 5]));
check('limits: a join just under the length', 10000000, js('Array(10).fill("x".repeat(1000000)).join("").length'));
check('limits: join, memory', ['Memory limit', true, true], $stops('Array(9).fill("x".repeat(1000000)).join("")', ['maxMemory' => 8 << 20]));
check('limits: repeat, memory', ['Memory limit', true, true], $stops('"x".repeat(9000000)', ['maxMemory' => 4 << 20]));
check('limits: a large list, memory', ['Memory limit', true, true], $stops('Array(1000000)', ['maxMemory' => 4 << 20]));
check('limits: many large texts', ['Memory limit', true, true], $stops('const a = []; for (let i = 0; i < 900; i++) a.push("x".repeat(9000000) + i)', ['timeLimit' => 10, 'maxMemory' => 64 << 20]));
check('limits: many large lists', ['Memory limit', true, true], $stops('const a = []; for (let i = 0; i < 900; i++) a.push(Array(1000000))', ['timeLimit' => 10, 'maxMemory' => 64 << 20]));
check('limits: memory not catchable', ['Memory limit', true, true], $stops('try { Array(1000000) } catch (e) { 1 } finally { 2 }', ['maxMemory' => 4 << 20]));
check('limits: split of a large text', ['RangeError', true, true], $stops($name('"a,".repeat(4000000).split(",")'), ['timeLimit' => 5]));
check('limits: split with a limit', ['a', 'b'], js('"a,b,c,d".split(",", 2)'));
check('limits: characters of a large text', ['RangeError', true, true], $stops($name('[..."a".repeat(4000000)]'), ['timeLimit' => 5]));
check('limits: a replacement text that repeats the text', ['RangeError', true, true], $stops($name('("a" + "b".repeat(5000000)).replace("a", "$\'".repeat(1000))'), ['timeLimit' => 5]));
check('limits: JSON escapes', ['RangeError', true, true], $stops($name('JSON.stringify("<".repeat(9000000))'), ['timeLimit' => 5]));
check('limits: dropped lists that refer to each other are freed', ['ok', true, true], $stops('for (let i = 0; i < 200; i++) { const a = [Array(100000)]; a.push(a); } "ok"', ['timeLimit' => 10, 'maxMemory' => 32 << 20]));
check('limits: a share of what memory_limit leaves', ['Memory limit', true], (function () use ($stops) {
    $old = ini_set('memory_limit', (string) (memory_get_usage(true) + (64 << 20)));
    try {
        return array_slice($stops('const a = []; for (let i = 0; i < 900; i++) a.push("x".repeat(3000000) + i)', ['timeLimit' => 10]), 0, 2);
    } finally {
        ini_set('memory_limit', $old);
    }
})());
check('limits: a function called after the run has its own time', 3, (function () {
    $fn = (new Interpreter(['timeLimit' => 0.05]))->run(Parser::parse('a => Math.max(...a)'));
    usleep(60000);
    return $fn([1, 3, 2]);
})());

echo $failures === 0 ? "All $count checks passed\n" : "$failures of $count checks failed\n";
exit($failures === 0 ? 0 : 1);
