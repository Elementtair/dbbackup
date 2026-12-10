<?php

declare(strict_types=1);

namespace ForkBB\Ext\DbBackup\Pages;

use ForkBB\Models\Page;
use ForkBB\Models\Pages\Admin;
use PDO;
use Throwable;
use function \ForkBB\__;

class AdminDbBackup extends Admin
{
    /**
     * Affichage de la page et traitement de l'import (.sql ou .sql.gz)
     */
        public function view(array $args, string $method): Page
    {
        $this->c->Lang->load('validator');
        $this->c->Lang->load('dbbackup', '', \dirname(__DIR__, 2) . '/lang');

        if ('POST' === $method) {
            if (empty($_POST) && empty($_FILES)) {
                return $this->c->Message->message('Err post max size');
            }

            $v = $this->c->Validator->reset()
                ->addRules([
                    'token'   => 'token:AdminDbBackupImport',
                    'confirm' => 'checkbox',
                ]);

            if (! $v->validation($_POST)) {
                $message         = $this->c->Message;
                $message->fIswev = $v->getErrors();

                return $message->message('');
            }

            if ('1' !== $v->confirm) {
                return $this->c->Message->message('Err no confirm');
            }

            if (empty($_FILES['sql_file']['tmp_name']) || UPLOAD_ERR_OK !== $_FILES['sql_file']['error']) {
                $errCode = $_FILES['sql_file']['error'] ?? -1;

                return $this->c->Message->message(['Err upload code %s', (string) $errCode]);
            }

            $filename = (string) $_FILES['sql_file']['name'];
            $isGzip   = \str_ends_with(\strtolower($filename), '.sql.gz');
            $isSql    = \str_ends_with(\strtolower($filename), '.sql');

            if (! $isSql && ! $isGzip) {
                return $this->c->Message->message('Err invalid extension');
            }

            if ($isGzip && ! \function_exists('\\gzopen')) {
                return $this->c->Message->message('Err zlib missing');
            }

            $wasInMaintenance = (1 === $this->config->b_maintenance);

                        $wasInMaintenance = (1 === $this->config->b_maintenance);

            if (! $wasInMaintenance) {
                if ('' === (string) $this->config->o_maintenance_message) {
                    $msg = __('Default maintenance restore msg');
                    $this->c->DB->exec(
                        "UPDATE ::config SET conf_value = ?s:msg WHERE conf_name = 'o_maintenance_message'",
                        [':msg' => $msg]
                    );
                }
                $this->c->DB->exec(
                    "UPDATE ::config SET conf_value = '1' WHERE conf_name = 'b_maintenance'"
                );
                $this->c->Cache->clear();
            }


            try {
                $count = $this->importDatabase($_FILES['sql_file']['tmp_name'], $isGzip);

                $this->c->Log->info("DbBackup: Base restaurée par {$this->user->username} ({$filename}, {$count} requêtes)");
            } catch (Throwable $e) {
                $this->c->Log->error("DbBackup: Échec de la restauration par {$this->user->username} - " . $e->getMessage());

                return $this->c->Message->message(['Err sql import %s', $e->getMessage()]);
            } finally {
                if (! $wasInMaintenance) {
                    $this->c->DB->exec(
                        "UPDATE ::config SET conf_value = '0' WHERE conf_name = 'b_maintenance'"
                    );
                }
                $this->c->Cache->clear();
            }

            $message         = $this->c->Message;
            $message->fIswev = [
                [FORK_MESS_SUCC, ['Success restore banner %s', (string) $count]],
            ];

            return $message->message(['Success restore body %s', (string) $count]);
        }

        $this->c->View->addTplDir(\dirname(__DIR__, 2) . '/templates', 5);
        $this->nameTpl    = 'admin_dbbackup';
        $this->aIndex     = 'dbbackup';
        $this->formExport = $this->buildExportForm();
        $this->formImport = $this->buildImportForm();

        return $this;
    }


    /**
     * Génère et force le téléchargement du dump SQL (.sql ou .sql.gz)
     */
        public function export(array $args, string $method): Page
    {
        $this->c->Lang->load('dbbackup', '', \dirname(__DIR__, 2) . '/lang');

        $v = $this->c->Validator->reset()
            ->addRules([
                'token'          => 'token:AdminDbBackupExport',
                'exclude_search' => 'checkbox',
                'gzip'           => 'checkbox',
            ]);

        if (! $v->validation($_POST)) {
            return $this->c->Message->message($this->c->Csrf->getError() ?? 'Err invalid token');
        }


        if (\function_exists('\\set_time_limit')) {
            \set_time_limit(0);
        }

        $excludeSearch = ('1' === $v->exclude_search);
        $useGzip       = ('1' === $v->gzip && \function_exists('\\gzopen'));
        $ext           = $useGzip ? '.sql.gz' : '.sql';
        $filename      = 'forkbb_backup_' . \date('Y-m-d_H-i-s') . $ext;

        $this->c->Log->info(
            "DbBackup: Export lancé par {$this->user->username} ({$filename}" . ($excludeSearch ? ', sans index de recherche' : '') . ')'
        );

        while (\ob_get_level() > 0) {
            \ob_end_clean();
        }

        \header('Content-Type: ' . ($useGzip ? 'application/gzip' : 'application/sql; charset=utf-8'));
        \header('Content-Disposition: attachment; filename="' . $filename . '"');
        \header('Pragma: no-cache');
        \header('Expires: 0');

                $deflate = $useGzip ? \deflate_init(\ZLIB_ENCODING_GZIP, ['level' => 6]) : null;
        $write   = static function (string $str) use ($deflate): void {
            if (null !== $deflate) {
                $chunk = \deflate_add($deflate, $str, \ZLIB_NO_FLUSH);
                if ('' !== $chunk) {
                    echo $chunk;
                }
            } else {
                echo $str;
            }
        };


        $write("-- ForkBB SQL Dump\n");
        $write('-- Date: ' . \date('Y-m-d H:i:s') . "\n\n");
        $write("SET NAMES utf8mb4;\n");
        $write("SET FOREIGN_KEY_CHECKS = 0;\n\n");

        $db           = $this->c->DB;
        $prefix       = $this->c->DB_PREFIX ?? '';
        $searchTables = [
            $prefix . 'search_words',
            $prefix . 'search_matches',
            $prefix . 'search_cache',
        ];

        $stmt   = $db->query('SHOW TABLES');
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($tables as $table) {
            if ('' !== $prefix && ! \str_starts_with($table, $prefix)) {
                continue;
            }

            $escapedTable = '`' . \str_replace('`', '``', $table) . '`';
            $createStmt   = $db->query("SHOW CREATE TABLE {$escapedTable}")->fetch(PDO::FETCH_ASSOC);
            $createSql    = $createStmt['Create Table'] ?? \array_values($createStmt)[1] ?? '';

            $write("DROP TABLE IF EXISTS {$escapedTable};\n");
            $write($createSql . ";\n\n");

            // Si l'exclusion est cochée, on garde la structure mais on saute les données de recherche
            if ($excludeSearch && \in_array($table, $searchTables, true)) {
                $write("-- Données ignorées (index de recherche reconstructible)\n\n");
                continue;
            }

            $rowsStmt = $db->query("SELECT * FROM {$escapedTable}");
            while ($row = $rowsStmt->fetch(PDO::FETCH_ASSOC)) {
                $cols   = [];
                $values = [];

                foreach ($row as $col => $val) {
                    $cols[]   = '`' . \str_replace('`', '``', (string) $col) . '`';
                    $values[] = (null === $val) ? 'NULL' : $db->quote((string) $val);
                }

                $write("INSERT INTO {$escapedTable} (" . \implode(', ', $cols) . ') VALUES (' . \implode(', ', $values) . ");\n");
            }

            $write("\n");
            if (! $useGzip) {
                \flush();
            }
        }

        $write("SET FOREIGN_KEY_CHECKS = 1;\n");

        if (null !== $deflate) {
            echo \deflate_add($deflate, '', \ZLIB_FINISH);
        }

        exit;

    }


       /**
     * Exécute un fichier .sql ou .sql.gz via le PDO natif
     */
    protected function importDatabase(string $filePath, bool $isGzip = false): int
    {
        if (\function_exists('\\set_time_limit')) {
            \set_time_limit(0);
        }

        $handle = $isGzip ? \gzopen($filePath, 'rb') : \fopen($filePath, 'rb');
        if (false === $handle) {
            throw new \RuntimeException('Impossible d\'ouvrir le fichier de sauvegarde.');
        }

        $db     = $this->c->DB;
        $getPdo = \Closure::bind(function (): \PDO {
            return $this->pdo;
        }, $db, $db);
        $pdo = $getPdo();

        $query = '';
        $count = 0;

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec('SET UNIQUE_CHECKS = 0');
        $pdo->exec('SET AUTOCOMMIT = 0');

        try {
            while (($line = $isGzip ? \gzgets($handle) : \fgets($handle)) !== false) {
                $trimmed = \trim($line);

                if ('' === $query && ('' === $trimmed || \str_starts_with($trimmed, '--') || \str_starts_with($trimmed, '#'))) {
                    continue;
                }

                $query .= $line;

                if (\str_ends_with($trimmed, ';')) {
                    $clean = \str_replace(["\\\\", "\\'"], '', $query);
                    if (0 === (\substr_count($clean, "'") % 2)) {
                        $pdo->exec($query);
                        $query = '';
                        ++$count;
                    }
                }
            }

            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        } finally {
            $isGzip ? \gzclose($handle) : \fclose($handle);
            $pdo->exec('SET AUTOCOMMIT = 1');
            $pdo->exec('SET UNIQUE_CHECKS = 1');
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        if (0 === $count) {
            throw new \RuntimeException('Aucune requête SQL valide trouvée dans le fichier.');
        }

        return $count;
    }

        protected function buildExportForm(): array
    {
        $fields = [
            'exclude_search' => [
                'type'    => 'checkbox',
                'label'   => 'Exclude search label',
                'checked' => true,
            ],
        ];

        if (\function_exists('\\deflate_init')) {
            $fields['gzip'] = [
                'type'    => 'checkbox',
                'label'   => 'Compress gzip label',
                'checked' => true,
            ];
        }

        return [
            'action' => $this->c->Router->link('AdminDbBackupExport'),
            'hidden' => [
                'token' => $this->c->Csrf->create('AdminDbBackupExport'),
            ],
            'sets' => [
                'export-info' => [
                    'inform' => [
                        [
                            'message' => 'Export info',
                        ],
                    ],
                ],
                'export-box' => [
                    'legend' => 'Export legend',
                    'fields' => $fields,
                ],
            ],
            'btns' => [
                'export' => [
                    'type'  => 'submit',
                    'value' => __('Download backup btn'),
                ],
            ],
        ];
    }

    protected function buildImportForm(): array
    {
        return [
            'action'  => $this->c->Router->link('AdminDbBackup'),
            'enctype' => 'multipart/form-data',
            'hidden'  => [
                'token' => $this->c->Csrf->create('AdminDbBackupImport'),
            ],
            'sets' => [
                'import-info' => [
                    'inform' => [
                        [
                            'message' => 'Import info warning',
                        ],
                    ],
                ],
                'import-box' => [
                    'legend' => 'Import legend',
                    'fields' => [
                        'sql_file' => [
                            'type'    => 'file',
                            'caption' => 'Import file caption',
                            'accept'  => '.sql,.gz',
                        ],
                        'confirm' => [
                            'type'    => 'checkbox',
                            'label'   => 'Import confirm label',
                            'checked' => false,
                        ],
                    ],
                ],
            ],
            'btns' => [
                'import' => [
                    'type'  => 'submit',
                    'value' => __('Import submit btn'),
                ],
            ],
        ];
    }
}
