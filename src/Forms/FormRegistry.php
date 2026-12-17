<?php

declare(strict_types=1);

namespace TinyTickets\Forms;

use TinyTickets\Core\HttpException;
use RuntimeException;

/**
 * Discovers data-driven form templates from config/forms/*.json.
 *
 * Adding a new form type or customising an existing one is purely a data
 * change: drop a <name>.json file into the forms directory and the API serves
 * it immediately. No central allow-list needs editing.
 */
final class FormRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $templates = [];
    private bool $discovered = false;

    public function __construct(private readonly string $directory)
    {
    }

    public static function fromDirectory(string $directory): self
    {
        return new self($directory);
    }

    /** @return string[] */
    public function names(): array
    {
        $this->discover();
        $names = array_keys($this->templates);
        sort($names);
        return $names;
    }

    public function has(string $name): bool
    {
        $this->discover();
        return isset($this->templates[$name]);
    }

    /** @return array<string, mixed> */
    public function get(string $name): array
    {
        $this->discover();
        if (!isset($this->templates[$name])) {
            throw HttpException::notFound('Form template not found.', 'form_not_found');
        }
        return $this->templates[$name];
    }

    /**
     * Register a template programmatically (used by modules/plugins that do
     * not ship a JSON file). File-based forms remain the default.
     *
     * @param array<string, mixed> $template
     */
    public function register(string $name, array $template): void
    {
        if (preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
            throw new RuntimeException('Invalid form template name: ' . $name);
        }
        $this->templates[$name] = $template;
    }

    private function discover(): void
    {
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;
        $files = glob(rtrim($this->directory, '/') . '/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $name = basename($file, '.json');
            if (preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new RuntimeException('Form template is invalid: ' . $name);
            }
            if (!isset($this->templates[$name])) {
                $this->templates[$name] = $decoded;
            }
        }
    }
}
