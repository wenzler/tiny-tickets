<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use TinyTickets\Apps\AppRuntimeRegistry;


/**
 * Shared relational collection catalog used by SQLite and PostgreSQL stores.
 * Every logical tenant JSON document maps to one table; explicit columns are
 * derived from the same definitions for both SQL dialects.
 */
final class SqlCollectionCatalog
{
    /** @return string[] high-volume tables partitioned by created time in PostgreSQL */
    public static function highVolumeTables(): array
    {
        return AppRuntimeRegistry::builtIn()->highVolumeTables();
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>,highVolume?:bool}> */
    public static function specs(): array
    {
        return AppRuntimeRegistry::builtIn()->storageCollections();
    }
}
