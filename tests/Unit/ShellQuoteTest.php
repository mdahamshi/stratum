<?php

use App\Support\ShellQuote;
use Tests\TestCase;

uses(TestCase::class);

test('quote wraps plain string in single quotes', function () {
    expect(ShellQuote::quote('simple'))->toBe("'simple'");
});

test('quote escapes embedded single quotes', function () {
    expect(ShellQuote::quote("it's"))->toBe("'it'\\''s'");
    expect(ShellQuote::quote("don't stop"))->toBe("'don'\\''t stop'");
});

test('quote handles multiple embedded single quotes', function () {
    expect(ShellQuote::quote("a'b'c"))->toBe("'a'\\''b'\\''c'");
});

test('quote handles empty string', function () {
    expect(ShellQuote::quote(''))->toBe("''");
});

test('quote handles string with only single quotes', function () {
    expect(ShellQuote::quote("'''"))->toBe("''\\'''\\'''\\'''");
});

test('quote handles special characters other than single quote', function () {
    expect(ShellQuote::quote('path with spaces'))->toBe("'path with spaces'");
    expect(ShellQuote::quote('path/with/slashes'))->toBe("'path/with/slashes'");
    expect(ShellQuote::quote('path;rm -rf /'))->toBe("'path;rm -rf /'");
    expect(ShellQuote::quote('path$(cmd)'))->toBe("'path$(cmd)'");
    expect(ShellQuote::quote('path`cmd`'))->toBe("'path`cmd`'");
});

test('paths joins space-separated quoted paths', function () {
    expect(ShellQuote::paths(['/a', '/b', '/c']))->toBe("'/a' '/b' '/c'");
});

test('paths handles single path', function () {
    expect(ShellQuote::paths(['/single']))->toBe("'/single'");
});

test('paths handles empty array', function () {
    expect(ShellQuote::paths([]))->toBe('');
});

test('paths escapes embedded quotes in each element', function () {
    expect(ShellQuote::paths(["/a'b", "/c'd"]))->toBe("'/a'\\''b' '/c'\\''d'");
});

test('paths handles paths with special chars', function () {
    expect(ShellQuote::paths(['/path with spaces', '/path;rm -rf']))->toBe("'/path with spaces' '/path;rm -rf'");
});
