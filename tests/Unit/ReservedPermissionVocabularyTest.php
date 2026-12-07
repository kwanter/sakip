<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\PermissionManagementController;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SECURITY (plan-refactor-security-remediation-v1.1 SEC-201, review
 * R2-STD-01): the reserved permission vocabulary must mechanically cover
 * EVERY authority-bearing permission literal in the codebase — Spatie
 * resolves gate abilities by permission NAME, so any unreserved literal can
 * be minted by a Super Admin (or historically by a delegated manager) and
 * exchanged for unsupervised authority.
 *
 * This is the ALT-101 drift guard: it scans app/Policies, app/Providers,
 * app/Http, resources/views and the route files for ability literals
 * (hasPermissionTo / hasPermission / hasAnyPermission / Gate::define /
 * authorize() / SakipAuthority::allows()/allowsAny() / can: middleware /
 * ->can() / Blade @can, @cannot, @canany) and asserts the reserved union
 * covers them. Ability strings built at runtime are outside its reach.
 * When this test fails, extend
 * PermissionManagementController::RESERVED_POLICY_PERMISSION_NAMES with the
 * reported names and cite the consuming file in the constant docblock.
 */
class ReservedPermissionVocabularyTest extends TestCase
{
    private const SCAN_DIRECTORIES = ['app/Policies', 'app/Providers', 'app/Http/Controllers', 'app/Http/Requests', 'resources/views'];

    private const SCAN_FILES = ['routes/web.php', 'routes/web_sakip.php', 'routes/api.php', 'routes/console.php'];

    #[Test]
    public function every_authority_bearing_permission_literal_is_reserved(): void
    {
        $reserved = $this->reservedPermissionNames();
        $literals = $this->scanAuthorityLiterals();

        $this->assertNotSame([], $literals, 'scanner found no literals — the scan regex is broken');

        $missing = array_values(array_diff($literals, $reserved));

        $this->assertSame(
            [],
            $missing,
            "Authority-bearing permission literals are not in the reserved set;\n".
            "extend RESERVED_POLICY_PERMISSION_NAMES (cite the consuming file):\n- ".
            implode("\n- ", $missing),
        );
    }

    #[Test]
    public function the_scanner_sees_authorize_and_reserved_authority_literals(): void
    {
        $literals = $this->scanAuthorityLiterals();

        foreach (['view', 'updatePassword', 'sakip.admin'] as $expected) {
            $this->assertContains($expected, $literals, "the scanner must see the {$expected} literal");
        }
    }

    #[Test]
    public function the_scanner_reads_underscore_and_dotted_literals(): void
    {
        // The filter once rejected '_', so every sakip.evidence.* literal and every
        // snake_case name was dropped before comparison while the class docblock
        // claimed the scan was mechanically complete.
        $literals = $this->scanAuthorityLiterals();

        foreach (['sakip.evidence.bulk_upload', 'sakip.data_collector'] as $expected) {
            $this->assertContains($expected, $literals, "the scanner must read the {$expected} literal");
        }
    }

    #[Test]
    public function the_authority_pattern_reads_both_quote_styles_in_authorize_calls(): void
    {
        $sample = <<<'PHP'
            $this->authorize('viewAny', Model::class);
            $this->authorize("manage", $model);
            SakipAuthority::allows($user, 'sakip.admin');
            SakipAuthority::allowsAny($user, ['a', 'b']);
            PHP;

        preg_match_all(self::AUTHORITY_PATTERN, $sample, $matches, PREG_SET_ORDER);

        $names = [];
        foreach ($matches as $match) {
            foreach (array_slice($match, 1) as $segment) {
                foreach (str_getcsv((string) $segment) as $candidate) {
                    if ($candidate === null || $candidate === '') {
                        continue;
                    }

                    $names[] = trim($candidate, " \t'\"");
                }
            }
        }

        $this->assertSame(['viewAny', 'manage', 'sakip.admin', 'a', 'b'], $names);
    }

    /**
     * Invoke the controller's private reservedPermissionNames() so the guard
     * and this guard-of-the-guard can never drift apart.
     */
    private function reservedPermissionNames(): array
    {
        $method = new \ReflectionMethod(PermissionManagementController::class, 'reservedPermissionNames');

        return $method->invoke(app(PermissionManagementController::class));
    }

    /**
     * @return list<string> sorted unique authority-bearing literals
     */
    /**
     * Every authority-bearing call shape the drift guard reads. Quoted
     * ability names may use either quote style.
     */
    private const AUTHORITY_PATTERN =
        '/hasAnyPermission\\(\\s*\\[([^\\]]*)\\]'.       // hasAnyPermission(['a', 'b'])
        "|hasPermissionTo\\('([^']+)'\\)".               // hasPermissionTo('x')
        "|hasPermission\\('([^']+)'\\)".                 // hasPermission('x')
        "|Gate::define\\('([^']+)'".                     // Gate::define('x', ...)
        "|->can\\('([^']+)'".                            // $user->can('x')
        "|authorize\\(\\s*['\"]([^'\"]+)['\"]".         // $this->authorize('x', ...), Gate::authorize("x", ...)
        '|SakipAuthority::allows(?:Any)?\\(\\s*\$[A-Za-z_]+,\\s*\\[?([^\\]\\)]*)'. // SakipAuthority::allows($user, 'x') / allowsAny($user, [...])
        "|['\"]can:([a-zA-Z0-9\\-\\.]+)['\"]".          // middleware('can:x')
        "|@can\\w*\\s*\\(\\s*'([^']+)'".                  // @can('x'), @cannot('x'), @canany('x')
        '|@can\\w*\\s*\\(\\s*\\[([^\\]]*)\\]/';          // @canany(['a', 'b'])

    private function scanAuthorityLiterals(): array
    {
        $pattern = self::AUTHORITY_PATTERN;

        $literals = [];

        $files = [];
        foreach (self::SCAN_DIRECTORIES as $directory) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory)));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        foreach (self::SCAN_FILES as $file) {
            if (is_file(base_path($file))) {
                $files[] = base_path($file);
            }
        }

        foreach ($files as $file) {
            $contents = file_get_contents($file);
            preg_match_all($pattern, $contents, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                // Every capture group may hold one literal or a comma list of
                // quoted literals (hasAnyPermission arrays).
                foreach (array_slice($match, 1) as $segment) {
                    if ($segment === '' || $segment === null) {
                        continue;
                    }
                    foreach (str_getcsv($segment) as $candidate) {
                        // The capture may open with the newline and indentation
                        // that follow the bracket, so whitespace must be part of
                        // the trim charlist; trimming only space/tab left the
                        // newline in place and silently dropped every literal
                        // whose array started on the next line.
                        $name = trim($candidate, " \t\n\r\0\x0B'\"");

                        if ($name === '' || str_contains($name, '$') || ! preg_match('/^[a-zA-Z0-9 ._\-]+$/', $name)) {
                            continue; // dynamic or non-name segment
                        }

                        $literals[$name] = true;
                    }
                }
            }
        }

        ksort($literals);

        return array_keys($literals);
    }
}
