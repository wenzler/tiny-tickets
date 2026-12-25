<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative ownership metadata for one tenant document/file owned by an app
 * runtime provider. Storage routing, SQL specs, deletion, layout migration and
 * archive ownership all derive from these definitions instead of repeated
 * file-name lists.
 */
final class AppDocumentDefinition
{
    /**
     * @param array<string,mixed> $columns
     */
    public function __construct(
        public readonly string $file,
        /** app = store in apps/<appId>/ on JSON volumes; core = tenant root */
        public readonly string $namespace = 'app',
        public readonly ?string $table = null,
        public readonly array $columns = [],
        public readonly bool $highVolume = false,
        /** Archive object type served by this document (null = not archiveable). */
        public readonly ?string $archiveType = null,
        public readonly bool $delete = true,
        public readonly bool $migrate = true,
        /** Optional transfer section metadata hints. */
        public readonly ?string $transferSection = null,
        public readonly ?string $transferPhase = null,
        public readonly bool $transferFullOnly = false,
    ) {
        if (trim($file) === '' || $file !== basename($file) || !str_ends_with($file, '.json')) {
            throw new \InvalidArgumentException('App document descriptors must use a tenant JSON filename: ' . $file);
        }
        if (!in_array($namespace, ['app', 'core'], true)) {
            throw new \InvalidArgumentException('App document namespace must be app or core: ' . $file);
        }
        if ($table === null && $columns !== []) {
            throw new \InvalidArgumentException('Document ' . $file . ' declares SQL columns without a table.');
        }
        if ($transferSection !== null && $transferPhase !== null && !in_array($transferPhase, ['blueprint', 'transactions', 'deferred'], true)) {
            throw new \InvalidArgumentException('Invalid transfer phase for document ' . $file . ': ' . $transferPhase);
        }
    }

    /** @return array<string,mixed> */
    public function toDescriptor(): array
    {
        return [
            'file' => $this->file,
            'namespace' => $this->namespace,
            'table' => $this->table,
            'columns' => $this->columns,
            'highVolume' => $this->highVolume,
            'archiveType' => $this->archiveType,
            'delete' => $this->delete,
            'migrate' => $this->migrate,
            'transferSection' => $this->transferSection,
            'transferPhase' => $this->transferPhase,
            'transferFullOnly' => $this->transferFullOnly,
        ];
    }

    /** @return array{table:string,columns:array<string,mixed>,highVolume?:bool} */
    public function collectionSpec(): array
    {
        $spec = ['table' => (string) $this->table, 'columns' => $this->columns];
        if ($this->highVolume) {
            $spec['highVolume'] = true;
        }
        return $spec;
    }

    public function isAppRouted(): bool
    {
        return $this->namespace === 'app';
    }
}
