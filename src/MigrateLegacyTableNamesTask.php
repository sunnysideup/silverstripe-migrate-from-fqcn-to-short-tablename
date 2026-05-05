<?php

namespace Sunnysideup\MigrateFromFqcnToShortTablename;

use Override;
use RuntimeException;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Migrates data from legacy FQCN-style tables (e.g. "Web_Project_Model_Class")
 * into the currently configured table_name for each DataObject, preserving IDs.
 *
 * For each DataObject subclass:
 *   1. Compute the legacy table name from the class FQCN (\ -> _).
 *   2. Look up the configured table_name via DataObjectSchema.
 *   3. If the legacy table exists AND has rows AND the target table exists AND
 *      is empty, copy rows across (IDs preserved) and drop the legacy table.
 *
 * Also handles _Live and _Versions suffix variants for Versioned objects.
 */
class MigrateLegacyTableNamesTask extends BuildTask
{
    protected static string $commandName = 'MigrateLegacyTableNamesTask';

    protected string $title = 'Migrate legacy namespaced table names';

    protected static string $description
        = 'Moves rows from legacy FQCN-style tables (e.g. Web_Project_Model_Class) into the configured table_name, preserving IDs, then drops the legacy table.';

    /**
     * Table-name suffixes added by Versioned. The migration is applied to each
     * suffix variant alongside the base table.
     */
    private const array TABLE_SUFFIXES = ['', '_Live', '_Versions'];


    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what would change without running any INSERT or DROP statements.'
            ),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        if ($dryRun) {
            $output->writeln('<info>DRY RUN — no changes will be written to the database.</info>');
        }

        $schema = DataObject::getSchema();
        $classes = ClassInfo::subclassesFor(DataObject::class, false);

        // tableList() returns [lowercase => actual_name]; build a fast lookup.
        $tableLookup = [];
        foreach (DB::get_schema()->tableList() as $key => $actual) {
            $tableLookup[strtolower((string) $actual)] = $actual;
        }

        foreach ($classes as $class) {
            $currentBase = $schema->tableName($class);
            $legacyBase = str_replace('\\', '_', $class);

            // Nothing to do if the class isn't namespaced or already matches.
            if ($currentBase === '' || $currentBase === $legacyBase) {
                continue;
            }

            foreach (self::TABLE_SUFFIXES as $suffix) {
                $legacy = $legacyBase . $suffix;
                $target = $currentBase . $suffix;

                $legacyActual = $tableLookup[strtolower($legacy)] ?? null;
                $targetActual = $tableLookup[strtolower($target)] ?? null;

                // (1) Legacy table must exist.
                if ($legacyActual === null) {
                    continue;
                }

                // (2) Target table must exist.
                if ($targetActual === null) {
                    $output->writeln(
                        sprintf("<comment>[%s] legacy '%s' exists but target '%s' does not — skipping</comment>", $class, $legacy, $target)
                    );
                    continue;
                }

                $legacyCount = (int) DB::query(sprintf('SELECT COUNT(*) FROM "%s"', $legacyActual))->value();
                $targetCount = (int) DB::query(sprintf('SELECT COUNT(*) FROM "%s"', $targetActual))->value();

                if ($legacyCount === 0) {
                    // Empty legacy table — safe to drop, nothing to copy.
                    if ($dryRun) {
                        $output->writeln(sprintf("<info>[DRY] [%s] would drop empty legacy table '%s'</info>", $class, $legacy));
                    } else {
                        DB::query(sprintf('DROP TABLE "%s"', $legacyActual));
                        $output->writeln(sprintf("<info>[%s] dropped empty legacy table '%s'</info>", $class, $legacy));
                    }

                    continue;
                }

                if ($targetCount > 0) {
                    $output->writeln(
                        sprintf("<comment>[%s] target '%s' already has %d rows; legacy '%s' has %s — skipping (manual review)</comment>", $class, $target, $targetCount, $legacy, $legacyCount)
                    );
                    continue;
                }

                // (3) Move rows, then drop the legacy table.
                $this->copyRows($legacyActual, $targetActual, $output, $dryRun);

                if ($dryRun) {
                    $output->writeln(
                        sprintf("<info>[DRY] [%s] would migrate %s rows '%s' -> '%s' and drop the legacy table</info>", $class, $legacyCount, $legacy, $target)
                    );
                } else {
                    DB::query(sprintf('DROP TABLE "%s"', $legacyActual));
                    $output->writeln(
                        sprintf("<info>[%s] migrated %s rows '%s' -> '%s' and dropped legacy table</info>", $class, $legacyCount, $legacy, $target)
                    );
                }
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Copy every row from $from into $to using the intersection of their
     * columns. IDs are preserved because the ID column is included in the
     * explicit column list. When $dryRun is true, the column analysis is
     * still reported but no INSERT is executed.
     */
    private function copyRows(string $from, string $to, PolyOutput $output, bool $dryRun): void
    {
        $fromColumns = array_keys(DB::field_list($from));
        $toColumns = array_keys(DB::field_list($to));
        $shared = array_values(array_intersect($fromColumns, $toColumns));

        if (!in_array('ID', $shared, true)) {
            throw new RuntimeException(
                sprintf("Cannot migrate '%s' -> '%s': no shared ID column (cannot preserve IDs)", $from, $to)
            );
        }

        $droppedFromLegacy = array_diff($fromColumns, $toColumns);
        if ($droppedFromLegacy !== []) {
            $output->writeln(
                '<comment>  columns in legacy not present in target (will be dropped): '
                . implode(', ', $droppedFromLegacy) . '</comment>'
            );
        }

        $colList = implode(', ', array_map(static fn ($c) => sprintf('"%s"', $c), $shared));

        if ($dryRun) {
            $output->writeln(sprintf('<comment>  [DRY] would run: INSERT INTO "%s" (%s) SELECT %s FROM "%s"</comment>', $to, $colList, $colList, $from));
            return;
        }

        $conn = DB::get_conn();
        $conn->transactionStart();
        try {
            $conn->query(sprintf('INSERT INTO "%s" (%s) SELECT %s FROM "%s"', $to, $colList, $colList, $from));
            $conn->transactionEnd();
        } catch (Throwable $throwable) {
            $conn->transactionRollback();
            throw $throwable;
        }
    }
}
