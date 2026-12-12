<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\OpsHub\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Static cross-service & Blade method-integrity guard.
 *
 * Ensures every cross-class static call (`Service::method()`), typed-property call
 * (`$this->svc->method()`), constructor chain (`(new Service())->method()`), local
 * instance call (`$svc = new Service(); $svc->method()`), and Blade static service call
 * targets a real `public` method on the corresponding Ops Hub class.
 */
final class CrossServiceMethodIntegrityTest extends TestCase
{
    public function test_all_cross_service_and_blade_method_calls_exist_and_are_public(): void
    {
        $root = dirname(__DIR__);
        $methodsByClass = [];

        $srcIter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src'));
        foreach ($srcIter as $f) {
            if (! $f->isFile() || $f->getExtension() !== 'php') {
                continue;
            }
            $code = self::stripPhpComments((string) file_get_contents($f->getPathname()));
            if (! preg_match('/\bclass\s+([A-Za-z0-9_]+)/', $code, $cm)) {
                continue;
            }
            $cls = $cm[1];
            $methodsByClass[$cls] = [];
            if (preg_match_all('/\b(public|protected|private)\s+(?:static\s+)?function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    $methodsByClass[$cls][$m[2]] = $m[1];
                }
            }
        }

        $this->assertNotEmpty($methodsByClass);
        $missing = [];

        // Scan every PHP source file in src/
        $srcIter2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src'));
        foreach ($srcIter2 as $f) {
            if (! $f->isFile() || $f->getExtension() !== 'php') {
                continue;
            }
            $rel = ltrim(str_replace($root, '', $f->getPathname()), '/');
            $code = self::stripPhpComments((string) file_get_contents($f->getPathname()));
            $selfCls = preg_match('/\bclass\s+([A-Za-z0-9_]+)/', $code, $cm) ? $cm[1] : '';

            // 1. ClassName::method(
            if (preg_match_all('/\b([A-Z][A-Za-z0-9_]+)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $cls = $hit[1];
                    $meth = $hit[2];
                    if (! isset($methodsByClass[$cls])) {
                        continue;
                    }
                    if (! isset($methodsByClass[$cls][$meth]) || ($cls !== $selfCls && $methodsByClass[$cls][$meth] !== 'public')) {
                        $missing[] = "{$rel} -> {$cls}::{$meth}()";
                    }
                }
            }

            // 2. (new ClassName(...))->method(
            if (preg_match_all('/new\s+([A-Z][A-Za-z0-9_]+)\s*\([^)]*\)\s*\)\s*->\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $cls = $hit[1];
                    $meth = $hit[2];
                    if (! isset($methodsByClass[$cls])) {
                        continue;
                    }
                    if (! isset($methodsByClass[$cls][$meth]) || ($cls !== $selfCls && $methodsByClass[$cls][$meth] !== 'public')) {
                        $missing[] = "{$rel} -> (new {$cls})->{$meth}()";
                    }
                }
            }

            // 3. Typed property calls: $this->prop->method(
            if (preg_match_all('/(?:private|protected|public)\s+(?:readonly\s+)?\??([A-Z][A-Za-z0-9_]+)\s+\$([a-zA-Z0-9_]+)/', $code, $pm, PREG_SET_ORDER)) {
                foreach ($pm as $ph) {
                    $cls = $ph[1];
                    $prop = $ph[2];
                    if (! isset($methodsByClass[$cls])) {
                        continue;
                    }
                    if (preg_match_all('/\$this->'.preg_quote($prop, '/').'->([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $cm, PREG_SET_ORDER)) {
                        foreach ($cm as $ch) {
                            $meth = $ch[1];
                            if (! isset($methodsByClass[$cls][$meth]) || ($cls !== $selfCls && $methodsByClass[$cls][$meth] !== 'public')) {
                                $missing[] = "{$rel} -> \$this->{$prop} ({$cls})->{$meth}()";
                            }
                        }
                    }
                }
            }

            // 4. Local instance calls: $var = new ClassName(...); $var->method(
            if (preg_match_all('/\$([a-zA-Z0-9_]+)\s*=\s*new\s+([A-Z][A-Za-z0-9_]+)\s*\(/', $code, $vm, PREG_SET_ORDER)) {
                foreach ($vm as $vh) {
                    $var = $vh[1];
                    $cls = $vh[2];
                    if (! isset($methodsByClass[$cls])) {
                        continue;
                    }
                    if (preg_match_all('/\$'.preg_quote($var, '/').'->([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $cm, PREG_SET_ORDER)) {
                        foreach ($cm as $ch) {
                            $meth = $ch[1];
                            if (! isset($methodsByClass[$cls][$meth]) || ($cls !== $selfCls && $methodsByClass[$cls][$meth] !== 'public')) {
                                $missing[] = "{$rel} -> \${$var} ({$cls})->{$meth}()";
                            }
                        }
                    }
                }
            }
        }

        // Scan every Blade view for static OpsHub\Services\*::method( calls
        $viewIter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views'));
        foreach ($viewIter as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            $rel = ltrim(str_replace($root, '', $f->getPathname()), '/');
            $code = (string) file_get_contents($f->getPathname());
            if (preg_match_all('/OpsHub\\\\Services\\\\([A-Z][A-Za-z0-9_]+)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $cls = $hit[1];
                    $meth = $hit[2];
                    if (! isset($methodsByClass[$cls][$meth]) || $methodsByClass[$cls][$meth] !== 'public') {
                        $missing[] = "{$rel} -> {$cls}::{$meth}()";
                    }
                }
            }
        }

        $this->assertSame([], $missing, "Undefined or non-public cross-service method calls detected:\n".implode("\n", $missing));
    }

    public function test_all_blade_templates_have_valid_directives_and_no_glued_syntax(): void
    {
        $root = dirname(__DIR__);
        $glued = [];
        $viewIter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/resources/views'));
        foreach ($viewIter as $f) {
            if (! $f->isFile() || ! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            $rel = ltrim(str_replace($root, '', $f->getPathname()), '/');
            $code = (string) file_get_contents($f->getPathname());
            // Blade treats `word@endif` like an email address and skips compiling the directive!
            if (preg_match_all('/[A-Za-z0-9_]@(if|elseif|else|endif|foreach|endforeach|forelse|endforelse|for|endfor)\b/', $code, $m)) {
                foreach ($m[0] as $bad) {
                    $glued[] = "{$rel}: {$bad}";
                }
            }
        }
        $this->assertSame([], $glued, "Glued Blade directives (missing space before @directive) detected:\n".implode("\n", $glued));
    }

    private static function stripPhpComments(string $source): string
    {
        $tokens = token_get_all($source);
        $out = '';
        foreach ($tokens as $tok) {
            if (is_array($tok)) {
                if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $out .= str_repeat("\n", substr_count($tok[1], "\n"));
                    continue;
                }
                $out .= $tok[1];
            } else {
                $out .= $tok;
            }
        }

        return $out;
    }
}
