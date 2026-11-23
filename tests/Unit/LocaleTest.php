<?php

declare(strict_types=1);

namespace PleskExt\DnsProviders\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PleskExt\DnsProviders\Domain\BindingStatus;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Plesk shows a missing message as `[[key]]`, and only at run time.
 */
final class LocaleTest extends TestCase
{
    private const PLIB = __DIR__ . '/../../src/plib';

    public function testEveryMessageUsedInTheCodeIsDefined(): void
    {
        $used = [];

        foreach ($this->sources() as $source) {
            $patterns = [
                // lmsg('key'), but not lmsg('prefix' . $suffix)
                "/lmsg\(\s*'(\w+)'(?!\s*\.)/",
                // lmsg($condition ? 'one' : 'other')
                "/lmsg\([^()']*\?\s*'(\w+)'\s*:\s*'(\w+)'/",
                // the row and section helpers of the views take a key
                "/\\$(?:row|section)\('(\w+)'/",
                // the application layer raises keys instead of sentences
                "/new UserError\(\s*'(\w+)'/",
                // stored notes are assembled from the prefix and a key
                "/'(note\w+)'/",
            ];

            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $source, $matches) > 0) {
                    array_push($used, ...$matches[1], ...($matches[2] ?? []));
                }
            }
        }

        self::assertGreaterThan(50, count($used), 'The patterns no longer find the messages.');
        self::assertSame([], array_values(array_diff(array_unique($used), array_keys($this->messages()))));
    }

    public function testEveryDefinedMessageIsUsed(): void
    {
        $sources = implode("\n", $this->sources());
        $unused = [];

        foreach (array_keys($this->messages()) as $key) {
            $builtAtRunTime = str_starts_with($key, 'status_') || (str_starts_with($key, 'run') && $key !== 'run');

            if (!$builtAtRunTime && !str_contains($sources, "'" . $key . "'")) {
                $unused[] = $key;
            }
        }

        self::assertSame([], $unused);
    }

    public function testEveryBindingStatusHasALabel(): void
    {
        $messages = $this->messages();

        foreach (BindingStatus::cases() as $status) {
            self::assertArrayHasKey('status_' . $status->value, $messages);
        }
    }

    public function testEverySyncRunColumnHasATitle(): void
    {
        $messages = $this->messages();

        foreach (['Started', 'Trigger', 'Status', 'Created', 'Updated', 'Deleted', 'Unchanged', 'Failures', 'Error'] as $column) {
            self::assertArrayHasKey('run' . $column, $messages);
        }
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        $messages = self::load(self::PLIB . '/resources/locales/en-US.php')['messages'] ?? null;

        self::assertIsArray($messages);
        self::assertNotSame([], $messages);

        $typed = [];

        foreach ($messages as $key => $message) {
            self::assertIsString($key);
            self::assertIsString($message);
            $typed[$key] = $message;
        }

        return $typed;
    }

    /**
     * @return array<string, mixed> the variables the file defines
     */
    private static function load(string $file): array
    {
        require $file;

        return get_defined_vars();
    }

    /**
     * @return list<string> the extension's own PHP and view sources
     */
    private function sources(): array
    {
        $sources = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::PLIB));

        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }

            $path = $file->getPathname();

            if (str_contains($path, '/vendor/') || str_contains($path, '/resources/')) {
                continue;
            }

            if (in_array($file->getExtension(), ['php', 'phtml'], true)) {
                $sources[] = (string) file_get_contents($path);
            }
        }

        return $sources;
    }
}
