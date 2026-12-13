<?php

if (!defined('ABSPATH')) {
    exit;
}

class ThemisDB_DB_Backup_Service {
    const INDEX_FILE = 'backup-index.jsonl';

    public static function ensure_storage() {
        $dir = self::get_storage_dir();
        $tmp = self::get_tmp_dir();

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        if (!is_dir($tmp)) {
            wp_mkdir_p($tmp);
        }

        self::protect_directory($dir);
    }

    public static function get_storage_dir() {
        $upload = wp_upload_dir();
        return trailingslashit($upload['basedir']) . 'themisdb-db-backups';
    }

    public static function get_tmp_dir() {
        return trailingslashit(self::get_storage_dir()) . 'tmp';
    }

    public static function get_index_path() {
        return trailingslashit(self::get_storage_dir()) . self::INDEX_FILE;
    }

    public static function list_backups() {
        self::ensure_storage();
        $index = self::get_index_path();

        if (!file_exists($index)) {
            return array();
        }

        $rows = array();
        $lines = @file($index, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$lines) {
            return array();
        }

        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $rows[] = $decoded;
            }
        }

        usort($rows, function($a, $b) {
            return strcmp((string) $b['created_at_utc'], (string) $a['created_at_utc']);
        });

        return $rows;
    }

    public static function verify_chain() {
        $entries = self::list_backups();
        $prev_chain = '';
        $issues = array();

        usort($entries, function($a, $b) {
            return strcmp((string) $a['created_at_utc'], (string) $b['created_at_utc']);
        });

        foreach ($entries as $entry) {
            $file = trailingslashit(self::get_storage_dir()) . $entry['zip_filename'];
            if (!file_exists($file)) {
                $issues[] = 'Fehlende Datei: ' . $entry['zip_filename'];
                continue;
            }

            $current_sha = hash_file('sha256', $file);
            if (!hash_equals((string) $entry['zip_sha256'], $current_sha)) {
                $issues[] = 'SHA256-Mismatch: ' . $entry['zip_filename'];
            }

            $calc_chain = self::build_chain_hash(
                $prev_chain,
                (string) $entry['zip_sha256'],
                (string) $entry['created_at_utc'],
                (string) $entry['zip_filename']
            );

            if (!hash_equals((string) $entry['chain_hash'], $calc_chain)) {
                $issues[] = 'Chain-Mismatch: ' . $entry['zip_filename'];
            }

            $calc_sig = self::build_signature($calc_chain);
            if (!hash_equals((string) $entry['signature'], $calc_sig)) {
                $issues[] = 'Signatur-Mismatch: ' . $entry['zip_filename'];
            }

            $prev_chain = (string) $entry['chain_hash'];
        }

        return array(
            'ok' => empty($issues),
            'issues' => $issues,
            'count' => count($entries),
        );
    }

    public static function create_backup($trigger = 'manual', $transfer_safe = false, $current_site_only = false, $destination_dir = '', $register_backup = true) {
        global $wpdb;

        if ($transfer_safe && is_multisite()) {
            return new WP_Error('transfer_multisite_unsupported', 'Einweg-Transfers sind im MVP nicht fuer Multisite freigegeben.');
        }

        self::ensure_storage();

        if (!class_exists('ZipArchive')) {
            return new WP_Error('zip_missing', 'ZipArchive ist auf diesem Server nicht verfuegbar.');
        }

        $storage = $destination_dir !== '' ? untrailingslashit($destination_dir) : self::get_storage_dir();
        wp_mkdir_p($storage);
        $tmp_dir = $destination_dir !== '' ? trailingslashit($storage) . 'tmp' : self::get_tmp_dir();
        wp_mkdir_p($tmp_dir);
        self::protect_directory($tmp_dir);

        $timestamp = gmdate('Ymd-His');
        $random = wp_generate_password(8, false, false);
        $base_name = 'db-backup-' . $timestamp . '-' . strtolower($random);

        $sql_path = trailingslashit($tmp_dir) . $base_name . '.sql';
        $meta_path = trailingslashit($tmp_dir) . $base_name . '-meta.json';
        $zip_name = $base_name . '.zip';
        $zip_path = trailingslashit($storage) . $zip_name;

        $written = self::write_sql_dump($sql_path, $transfer_safe, $current_site_only);
        if (is_wp_error($written)) {
            @unlink($sql_path);
            return $written;
        }

        $meta = array(
            'plugin' => 'themisdb-db-backup',
            'plugin_version' => THEMISDB_DB_BACKUP_VERSION,
            'created_at_utc' => gmdate('c'),
            'trigger' => $trigger,
            'site_url' => site_url(),
            'home_url' => home_url(),
            'db_name' => $transfer_safe ? '' : DB_NAME,
            'db_server' => $transfer_safe ? '' : DB_HOST,
            'wp_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'mysql_version' => (string) $wpdb->db_version(),
            'table_count' => ($transfer_safe || $current_site_only) ? count(self::get_dump_tables($transfer_safe, $current_site_only)) : self::count_tables(),
            'database_only' => true,
            'transfer_safe' => (bool) $transfer_safe,
            'table_prefix' => $wpdb->prefix,
            'tables' => self::get_dump_tables($transfer_safe, $current_site_only),
        );

        if (false === file_put_contents($meta_path, wp_json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX)) {
            @unlink($sql_path);
            return new WP_Error('manifest_write_failed', 'Backup-Manifest konnte nicht geschrieben werden.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($sql_path);
            @unlink($meta_path);
            return new WP_Error('zip_create_failed', 'ZIP-Datei konnte nicht erstellt werden.');
        }

        if (!$zip->addFile($sql_path, 'dump.sql') || !$zip->addFile($meta_path, 'backup-meta.json')) {
            $zip->close();
            @unlink($zip_path);
            @unlink($sql_path);
            @unlink($meta_path);
            return new WP_Error('zip_add_failed', 'ZIP-Inhalt konnte nicht hinzugefuegt werden.');
        }
        if (!$zip->close()) {
            @unlink($zip_path);
            @unlink($sql_path);
            @unlink($meta_path);
            return new WP_Error('zip_close_failed', 'ZIP konnte nicht abgeschlossen werden.');
        }

        @unlink($sql_path);
        @unlink($meta_path);

        $check_zip = new ZipArchive();
        if (true !== $check_zip->open($zip_path) || false === $check_zip->statName('dump.sql') || false === $check_zip->statName('backup-meta.json')) {
            if ($check_zip->status === ZipArchive::ER_OK) {
                $check_zip->close();
            }
            @unlink($zip_path);
            return new WP_Error('zip_verify_failed', 'Erzeugtes ZIP konnte nicht validiert werden.');
        }
        $check_zip->close();

        $sha256 = hash_file('sha256', $zip_path);
        $entries = self::list_backups();

        $prev_chain = '';
        if (!empty($entries)) {
            usort($entries, function($a, $b) {
                return strcmp((string) $a['created_at_utc'], (string) $b['created_at_utc']);
            });
            $last = end($entries);
            $prev_chain = isset($last['chain_hash']) ? (string) $last['chain_hash'] : '';
        }

        $created_at = gmdate('c');
        $chain_hash = self::build_chain_hash($prev_chain, $sha256, $created_at, $zip_name);
        $signature = self::build_signature($chain_hash);

        $entry = array(
            'zip_filename' => $zip_name,
            'zip_sha256' => $sha256,
            'zip_size_bytes' => filesize($zip_path),
            'created_at_utc' => $created_at,
            'trigger' => $trigger,
            'prev_chain_hash' => $prev_chain,
            'chain_hash' => $chain_hash,
            'signature' => $signature,
        );

        if ($register_backup) {
            self::append_index_entry($entry);
        }
        self::write_manifest_sidecar($zip_path . '.manifest.json', $entry);

        @chmod($zip_path, 0440);
        @chmod($zip_path . '.manifest.json', 0440);

        if ($register_backup) {
            self::enforce_retention();
        }

        $entry['zip_path'] = $zip_path;
        return $entry;
    }

    private static function append_index_entry($entry) {
        $line = wp_json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL;
        file_put_contents(self::get_index_path(), $line, FILE_APPEND | LOCK_EX);
    }

    private static function write_manifest_sidecar($path, $entry) {
        file_put_contents($path, wp_json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private static function count_tables() {
        global $wpdb;
        $tables = $wpdb->get_col('SHOW TABLES');
        return is_array($tables) ? count($tables) : 0;
    }

    private static function build_chain_hash($prev_chain_hash, $zip_sha256, $created_at, $filename) {
        $payload = $prev_chain_hash . '|' . $zip_sha256 . '|' . $created_at . '|' . $filename;
        return hash('sha256', $payload);
    }

    private static function build_signature($chain_hash) {
        $key = wp_salt('auth');
        return hash_hmac('sha256', $chain_hash, $key);
    }

    private static function enforce_retention() {
        $retention = (int) get_option('themisdb_db_backup_retention', 120);
        if ($retention <= 0) {
            return;
        }

        $entries = self::list_backups();
        if (count($entries) <= $retention) {
            return;
        }

        usort($entries, function($a, $b) {
            return strcmp((string) $a['created_at_utc'], (string) $b['created_at_utc']);
        });

        $to_remove = array_slice($entries, 0, count($entries) - $retention);
        foreach ($to_remove as $entry) {
            $zip = trailingslashit(self::get_storage_dir()) . $entry['zip_filename'];
            $manifest = $zip . '.manifest.json';

            if (file_exists($zip)) {
                @unlink($zip);
            }
            if (file_exists($manifest)) {
                @unlink($manifest);
            }
        }

        $kept = array_slice($entries, count($entries) - $retention);
        self::rebuild_chain_and_index($kept);
    }

    private static function rebuild_index($entries) {
        $index = self::get_index_path();
        $buffer = '';

        foreach ($entries as $entry) {
            $buffer .= wp_json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL;
        }

        file_put_contents($index, $buffer, LOCK_EX);
    }

    private static function rebuild_chain_and_index($entries) {
        $prev_chain = '';
        $recomputed = array();

        foreach ($entries as $entry) {
            $entry['prev_chain_hash'] = $prev_chain;
            $entry['chain_hash'] = self::build_chain_hash(
                $prev_chain,
                (string) $entry['zip_sha256'],
                (string) $entry['created_at_utc'],
                (string) $entry['zip_filename']
            );
            $entry['signature'] = self::build_signature((string) $entry['chain_hash']);

            $zip = trailingslashit(self::get_storage_dir()) . $entry['zip_filename'];
            self::write_manifest_sidecar($zip . '.manifest.json', $entry);

            $recomputed[] = $entry;
            $prev_chain = (string) $entry['chain_hash'];
        }

        self::rebuild_index($recomputed);
    }

    private static function write_sql_dump($sql_path, $transfer_safe = false, $current_site_only = false) {
        global $wpdb;

        $tables = self::get_dump_tables($transfer_safe, $current_site_only);
        if (!is_array($tables) || empty($tables)) {
            return new WP_Error('no_tables', 'Keine Tabellen fuer Backup gefunden.');
        }

        $fh = fopen($sql_path, 'wb');
        if (!$fh) {
            return new WP_Error('dump_open_failed', 'SQL-Datei konnte nicht geschrieben werden.');
        }

        if (($transfer_safe || $current_site_only) && false === $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')) {
            fclose($fh);
            return new WP_Error('snapshot_transaction_failed', 'Snapshot-Isolation konnte nicht aktiviert werden.');
        }
        if (($transfer_safe || $current_site_only) && false === $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT')) {
            fclose($fh);
            return new WP_Error('snapshot_transaction_failed', 'Konsistente Transfer-Transaktion konnte nicht gestartet werden.');
        }

        fwrite($fh, "-- ThemisDB DB Backup\n");
        fwrite($fh, '-- Created at UTC: ' . gmdate('c') . "\n");
        fwrite($fh, "SET NAMES utf8mb4;\n");
        fwrite($fh, "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO';\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $table = (string) $table;
            $create = $wpdb->get_row('SHOW CREATE TABLE `' . esc_sql($table) . '`', ARRAY_N);

            fwrite($fh, '-- --------------------------------------------------------' . "\n");
            fwrite($fh, '-- Table: ' . $table . "\n\n");

            fwrite($fh, 'DROP TABLE IF EXISTS `' . $table . '`;' . "\n");
            if (is_array($create) && isset($create[1])) {
                fwrite($fh, $create[1] . ';' . "\n\n");
            }

            self::write_table_rows($fh, $table, $transfer_safe);
            fwrite($fh, "\n");
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        if ($transfer_safe || $current_site_only) {
            $wpdb->query('COMMIT');
        }

        return true;
    }

    private static function get_dump_tables($transfer_safe = false, $current_site_only = false) {
        global $wpdb;
        $tables = $wpdb->get_col('SHOW TABLES');
        if (!is_array($tables)) {
            return array();
        }
        if (!$transfer_safe && !$current_site_only) {
            return $tables;
        }
        return array_values(array_filter($tables, function($table) use ($wpdb) {
            return 0 === strpos((string) $table, $wpdb->prefix);
        }));
    }

    private static function write_table_rows($fh, $table, $transfer_safe = false) {
        global $wpdb;

        $table_sql = self::escape_identifier($table);
        $offset = 0;
        $limit = 400;
        $primary = $transfer_safe ? self::get_primary_key_column($table) : '';

        while (true) {
            $order = $primary !== '' ? ' ORDER BY `' . self::escape_identifier($primary) . '` ASC' : '';
            $rows = $wpdb->get_results('SELECT * FROM `' . $table_sql . '`' . $order . ' LIMIT ' . (int) $offset . ', ' . (int) $limit, ARRAY_A);
            if (empty($rows)) {
                break;
            }

            $columns = array_keys($rows[0]);
            $column_sql = '`' . implode('`, `', array_map(array(__CLASS__, 'escape_identifier'), $columns)) . '`';

            foreach ($rows as $row) {
                if (
                    $transfer_safe
                    && class_exists('ThemisDB_DB_Transfer_Service')
                    && $table === $wpdb->options
                    && isset($row['option_name'])
                    && ThemisDB_DB_Transfer_Service::preserve_option($row['option_name'])
                ) {
                    continue;
                }
                $values = array();
                foreach ($columns as $col) {
                    $val = $row[$col];
                    if (is_null($val)) {
                        $values[] = 'NULL';
                    } else {
                        $values[] = "'" . self::sql_escape((string) $val) . "'";
                    }
                }

                fwrite(
                    $fh,
                    'INSERT INTO `' . $table_sql . '` (' . $column_sql . ') VALUES (' . implode(', ', $values) . ');' . "\n"
                );
            }

            if (count($rows) < $limit) {
                break;
            }

            $offset += $limit;
        }
    }

    private static function get_primary_key_column($table) {
        global $wpdb;
        $database = defined('DB_NAME') ? DB_NAME : '';
        if ($database === '') {
            return '';
        }
        return (string) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND CONSTRAINT_NAME = 'PRIMARY'
                 ORDER BY ORDINAL_POSITION LIMIT 1",
                $database,
                (string) $table
            )
        );
    }

    private static function sql_escape($value) {
        $map = array(
            "\\" => "\\\\",
            "\0" => "\\0",
            "\n" => "\\n",
            "\r" => "\\r",
            "'"  => "\\'",
            '"'  => '\\"',
            "\x1a" => "\\Z",
        );

        return strtr($value, $map);
    }

    private static function escape_identifier($identifier) {
        return str_replace('`', '``', (string) $identifier);
    }

    private static function protect_directory($dir) {
        $htaccess = trailingslashit($dir) . '.htaccess';
        $index_php = trailingslashit($dir) . 'index.php';

        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Deny from all\n", LOCK_EX);
        }

        if (!file_exists($index_php)) {
            file_put_contents($index_php, "<?php\n// Silence is golden.\n", LOCK_EX);
        }
    }
}
