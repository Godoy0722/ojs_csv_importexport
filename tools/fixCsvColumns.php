<?php

/**
 * @file plugins/importexport/csv/tools/fixCsvColumns.php
 *
 * Copyright (c) 2014-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class fixCsvColumns
 *
 * @ingroup plugins_importexport_csv
 *
 * @brief Rewrites a CSV in place so its columns match what the CSV Import plugin expects, keeping
 *        the original as a backup. Colors are used only on a terminal, and never when NO_COLOR is set.
 *
 * Usage: php plugins/importexport/csv/tools/fixCsvColumns.php <issues|users> <csvFile>
 */

require dirname(__FILE__, 5) . '/tools/bootstrap.inc.php';

import('plugins.importexport.csv.classes.handlers.CsvColumnStandardizer');

use PKP\Plugins\ImportExport\CSV\Classes\Exceptions\CsvColumnsException;
use PKP\Plugins\ImportExport\CSV\Classes\Handlers\CsvColumnStandardizer;

class fixCsvColumns extends CommandLineTool
{
    private const WRAP_WIDTH = 76;

    public function __construct($argv = [])
    {
        parent::__construct($argv);
        \PluginRegistry::loadPlugin('importexport', 'csv');
    }

    public function usage(): void
    {
        fwrite(STDERR, "\n" . __('plugins.importexport.csv.standardize.cli.usage', ['scriptName' => $this->scriptName]) . "\n\n");
    }

    public function execute(): void
    {
        if (count($this->argv) !== 2) {
            $this->usage();
            exit(1);
        }
        [$importType, $csvPath] = $this->argv;
        $standardizer = CsvColumnStandardizer::byImportType()[$importType] ?? null;
        if (!$standardizer) {
            fwrite(STDERR, "\n" . $this->paint(__('plugins.importexport.csv.invalidImportType', ['importType' => $importType]), 'red', STDERR) . "\n");
            $this->usage();
            exit(1);
        }
        if ($csvPath[0] !== '/') {
            $csvPath = PWD . '/' . $csvPath;
        }

        $standardizedPath = $csvPath . '.tmp';
        try {
            $standardization = $standardizer->standardize($csvPath, $standardizedPath);
        } catch (CsvColumnsException $e) {
            $this->fail($e);
        }

        echo "\n";
        if (!$standardization['changed']) {
            unlink($standardizedPath);
            echo $this->paint('✔ ' . __('plugins.importexport.csv.standardize.alreadyMatch'), 'bold green') . "\n\n";
            exit(0);
        }

        if ($standardization['removed'] || $standardization['added']) {
            echo $this->columnTable($standardization['removed'], $standardization['added'], $standardization['removedWithData']) . "\n";
            if ($standardization['removedWithData']) {
                echo $this->paint('* ' . __('plugins.importexport.csv.standardize.cli.removedWithData'), 'yellow') . "\n";
            }
        }
        if ($standardization['reordered']) {
            echo __('plugins.importexport.csv.standardize.reordered') . "\n";
        }
        if ($standardization['missingRequired']) {
            echo "\n" . $this->paint('⚠ ' . __('plugins.importexport.csv.standardize.missingRequired.title'), 'bold yellow') . "\n"
                . $this->indent(__('plugins.importexport.csv.standardize.missingRequired', ['columns' => implode(', ', $standardization['missingRequired'])])) . "\n"
                . $this->paint($this->indent(__('plugins.importexport.csv.standardize.missingRequired.hint')), 'cyan') . "\n";
        }
        echo "\n";

        $backup = $csvPath . '.' . date('Ymd-His') . '.bak';
        if (!copy($csvPath, $backup)) {
            unlink($standardizedPath);
            $this->fail(new CsvColumnsException(
                __('plugins.importexport.csv.standardize.error.notWritable.title'),
                __('plugins.importexport.csv.standardize.error.notWritable', ['file' => $backup]),
                __('plugins.importexport.csv.standardize.error.notWritable.hint')
            ));
        }
        rename($standardizedPath, $csvPath);

        echo $this->paint('✔ ' . __('plugins.importexport.csv.standardize.cli.updated'), 'bold green')
            . $this->paint(' ' . __('plugins.importexport.csv.standardize.cli.backupSavedAs'), 'dim') . ' '
            . (strpos($backup, PWD . '/') === 0 ? substr($backup, strlen(PWD) + 1) : $backup) . "\n\n";
    }

    /**
     * Every failure happens before the CSV is touched, so each one can promise nothing changed.
     */
    private function fail(CsvColumnsException $e): void
    {
        $message = "\n" . $this->paint("✖ {$e->title}", 'bold red', STDERR) . "\n\n" . $this->indent($e->getMessage()) . "\n";
        if ($e->hint !== '') {
            $message .= "\n" . $this->paint($this->indent($e->hint), 'cyan', STDERR) . "\n";
        }
        $message .= "\n" . $this->paint('  ' . __('plugins.importexport.csv.standardize.cli.nothingChanged'), 'dim', STDERR) . "\n\n";
        fwrite(STDERR, $message);
        exit(1);
    }

    /**
     * Removed and added column names side by side. Data-bearing removed columns are marked with "*".
     */
    private function columnTable(array $removed, array $added, array $removedWithData): string
    {
        $none = __('common.none');
        $left = array_map(fn ($column) => in_array($column, $removedWithData, true) ? "{$column} *" : $column, $removed);
        $leftTitle = __('plugins.importexport.csv.standardize.removed', ['count' => count($removed)]);
        $rightTitle = __('plugins.importexport.csv.standardize.added', ['count' => count($added)]);
        $leftWidth = max(array_map('mb_strlen', array_merge([$leftTitle, $none], $left)));
        $rightWidth = max(array_map('mb_strlen', array_merge([$rightTitle, $none], $added)));

        $border = fn (string $start, string $middle, string $end) => $this->paint(
            $start . str_repeat('─', $leftWidth + 2) . $middle . str_repeat('─', $rightWidth + 2) . $end,
            'dim'
        );
        $row = function (array $leftCell, array $rightCell) use ($leftWidth, $rightWidth) {
            $bar = $this->paint('│', 'dim');
            return $bar . ' ' . $this->paint($this->pad($leftCell[0], $leftWidth), $leftCell[1]) . ' '
                . $bar . ' ' . $this->paint($this->pad($rightCell[0], $rightWidth), $rightCell[1]) . ' ' . $bar;
        };
        $cell = function (array $items, int $index, string $style) use ($none) {
            if (!$items) {
                return $index === 0 ? [$none, 'dim'] : ['', ''];
            }
            if (!isset($items[$index])) {
                return ['', ''];
            }
            return [$items[$index], substr($items[$index], -2) === ' *' ? 'yellow' : $style];
        };

        $lines = [
            $border('┌', '┬', '┐'),
            $row([$leftTitle, 'bold red'], [$rightTitle, 'bold green']),
            $border('├', '┼', '┤'),
        ];
        for ($i = 0, $count = max(count($left), count($added), 1); $i < $count; $i++) {
            $lines[] = $row($cell($left, $i, 'red'), $cell($added, $i, 'green'));
        }
        $lines[] = $border('└', '┴', '┘');

        return implode("\n", $lines);
    }

    private function paint(string $text, string $styles, $stream = STDOUT): string
    {
        static $codes = ['bold' => '1', 'dim' => '2', 'red' => '31', 'green' => '32', 'yellow' => '33', 'cyan' => '36'];

        if ($styles === '' || getenv('NO_COLOR') !== false || !stream_isatty($stream)) {
            return $text;
        }
        $sequence = implode(';', array_map(fn ($style) => $codes[$style], explode(' ', $styles)));
        return "\033[{$sequence}m{$text}\033[0m";
    }

    private function pad(string $text, int $width): string
    {
        return $text . str_repeat(' ', max(0, $width - mb_strlen($text)));
    }

    private function indent(string $text): string
    {
        return '  ' . str_replace("\n", "\n  ", wordwrap($text, self::WRAP_WIDTH - 2));
    }
}

$tool = new fixCsvColumns($argv ?? []);
$tool->execute();
