<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RoundlyConsulting\Imports\Actions\Templates\BuildTemplateAction;
use RoundlyConsulting\Imports\Csv\CsvWriter;
use RoundlyConsulting\Imports\Csv\DelimiterSniffer;
use RoundlyConsulting\Imports\Definition\Field;
use RoundlyConsulting\Imports\Definition\Limits;
use RoundlyConsulting\Imports\Enums\TemplateFormat;
use RoundlyConsulting\Imports\Exceptions\ImportFileRejectedException;
use RoundlyConsulting\Imports\Mapping\HeaderNormalizer;
use RoundlyConsulting\Imports\Pipeline\CellNormalizer;
use RoundlyConsulting\Imports\Reading\Cell;
use RoundlyConsulting\Imports\Reading\ReadOptions;
use RoundlyConsulting\Imports\Reading\SpreadsheetFile;
use RoundlyConsulting\Imports\Support\Numbers;
use RoundlyConsulting\Imports\Tests\Support\XlsxBuilder;
use RoundlyConsulting\Imports\Xlsx\CellReference;
use RoundlyConsulting\Imports\Xlsx\InputMessage;
use RoundlyConsulting\Imports\Xlsx\NumberFormat;
use RoundlyConsulting\Imports\Xlsx\SerialDate;
use RoundlyConsulting\Imports\Xlsx\SheetLayout;
use RoundlyConsulting\Imports\Xlsx\XlsxWriter;

/*
 * The contract fixtures the Rust twin (imports-for-rust-laravel) copies byte-identical: the
 * package tables' SQLite schema, the XLSX writer's parts, the CSV writer and reader, the value
 * pipeline and the templates. Run with IMPORTS_WRITE_CONTRACT=1 to rewrite them.
 */

function importsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../../Fixtures/contract/'.$name;

    if (getenv('IMPORTS_WRITE_CONTRACT') === '1') {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function importsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * Every part of a workbook, in archive order, as [name, content].
 *
 * @return list<array{0: string, 1: string}>
 */
function importsContractParts(string $path): array
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::RDONLY);
    $parts = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $parts[] = [(string) $zip->getNameIndex($index), (string) $zip->getFromIndex($index)];
    }

    $zip->close();

    return $parts;
}

/**
 * A workbook's bytes with every entry's DOS time and date fixed (1980-01-01 00:00), in the local
 * headers and the central directory: libzip stamps the current time, so the bytes would change
 * on every run.
 */
function importsContractStableZip(string $bytes): string
{
    $end = strrpos($bytes, "PK\x05\x06");

    if ($end === false) {
        return $bytes;
    }

    /** @var array{1: int, 2: int} $directory */
    $directory = unpack('v', $bytes, $end + 10) + [2 => unpack('V', $bytes, $end + 16)[1]];
    $count = $directory[1];
    $offset = $directory[2];

    for ($entry = 0; $entry < $count && substr($bytes, $offset, 4) === "PK\x01\x02"; $entry++) {
        $bytes = substr_replace($bytes, "\x00\x00\x21\x00", $offset + 12, 4);
        $local = unpack('V', $bytes, $offset + 42)[1];

        if (substr($bytes, $local, 4) === "PK\x03\x04") {
            $bytes = substr_replace($bytes, "\x00\x00\x21\x00", $local + 10, 4);
        }

        /** @var array{1: int, 2: int, 3: int} $lengths */
        $lengths = unpack('v3', $bytes, $offset + 28);
        $offset += 46 + $lengths[1] + $lengths[2] + $lengths[3];
    }

    return $bytes;
}

/** @param array<string, mixed> $overrides */
function importsContractOptions(int $columns = 100, array $overrides = []): ReadOptions
{
    return new ReadOptions(...['limits' => new Limits(10240, 1000, $columns, 32767), ...$overrides]);
}

function importsContractTemp(string $extension): string
{
    return XlsxBuilder::path($extension);
}

/** The cells a reader yields, as [row => [[type, display] | null, …]]. */
function importsContractRows(string $path, ?ReadOptions $options = null): array
{
    try {
        $file = SpreadsheetFile::open($path, $options ?? importsContractOptions());
        $rows = ['headers' => $file->headers(), 'display_headers' => $file->displayHeaders(), 'rows' => []];

        foreach ($file->rows() as $number => $cells) {
            $rows['rows'][] = [$number, array_map(static fn (?Cell $cell): ?array => $cell === null ? null : [$cell->type->value, $cell->display()], $cells)];
        }

        $rows['meta'] = [
            'format' => $file->format()->value,
            'delimiter' => $file->delimiter(),
            'delimiter_source' => $file->delimiterSource()?->value,
            'encoding' => $file->encoding(),
            'date1904' => $file->date1904(),
            'sheet' => $file->sheet(),
            'sheets' => $file->sheets(),
        ];
        $file->close();

        return $rows;
    } catch (ImportFileRejectedException $exception) {
        return ['rejected' => $exception->reason->value];
    }
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['import_sessions', 'import_batches', 'import_row_results', 'imported_records'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    importsContract('schema.sqlite.json', importsContractJson($tables));
});

it('matches the xlsx writer contract fixture', function (): void {
    $workbooks = [];
    $write = static function (string $name, bool $shared, bool $date1904, Closure $build) use (&$workbooks): void {
        $path = importsContractTemp('xlsx');
        $writer = XlsxWriter::temporary($path, $shared, $date1904);
        $build($writer);
        $writer->close();
        $workbooks[$name] = importsContractParts($path);
        @unlink($path);
    };

    $mixed = [
        ['Name', 'Count', 'Price', 'Active', 'Born', 'Seen', 'Note'],
        ['Ada & <Lovelace>', 3, 12.5, true, CarbonImmutable::parse('2026-01-15 00:00:00'), CarbonImmutable::parse('2026-01-15 09:30:15'), "Line 1\nLine 2\r\n\"quoted\" 'single'"],
        ['=SUM(A1)', -7, 0.1 + 0.2, false, CarbonImmutable::parse('1900-03-01'), CarbonImmutable::parse('1999-12-31 23:59:59'), "tab\there"],
        ['+1', 0, 1.0E-7, null, null, null, ''],
        ['@x', PHP_INT_MAX, 123456789.125, true, null, null, "ctrl\x01\x02\x0Bgone\x1F"],
        ['Žltý kôň ľúbi ťavu', 1, -0.5, false, null, null, '日本語 ✓ 😀'],
        ['-1', '0042', '1e5', 'TRUE', null, null, ']]> & &amp;'],
    ];

    $write('inline', false, false, static function (XlsxWriter $writer) use ($mixed): void {
        $writer->addSheet('Data', $mixed);
    });

    $write('shared', true, false, static function (XlsxWriter $writer) use ($mixed): void {
        $writer->addSheet('Data', [...$mixed, ['Name', 'Name', '123', 123, '0042']]);
    });

    $write('date1904', false, true, static function (XlsxWriter $writer): void {
        $writer->addSheet('Dates', [[CarbonImmutable::parse('1904-01-01'), CarbonImmutable::parse('2026-06-30 12:00:00')]]);
    });

    $write('layout', false, false, static function (XlsxWriter $writer): void {
        $writer->defineName('_imports_status', 'Lists!$A$1:$A$3');
        $writer->defineName('Weird & "name"', 'Lists!$B$1:$B$2');
        $writer->addSheet('Assets', [
            ['Asset tag *', 'Price', 'Bought', 'Seen', 'Status', 'Owner', 'Code'],
            ['AST-1', 1299.5, CarbonImmutable::parse('2026-01-15'), CarbonImmutable::parse('2026-01-15 08:00'), 'active', 'Jane', '007'],
        ], new SheetLayout(
            boldHeader: true,
            freezeHeader: true,
            widths: [0 => 15, 1 => 10.555, 4 => 12, 6 => 61.0],
            formats: [0 => 'text', 1 => 'decimal:2', 2 => 'date', 3 => 'datetime', 5 => 'decimal:0', 6 => 'decimal:12'],
            lists: [4 => '_imports_status', 5 => '"Yes,No"'],
            prompts: [
                0 => new InputMessage('Asset tag — povinné', 'Jedinečné inventárne číslo, napr. "AST-0042" & <iné>'),
                1 => new InputMessage(str_repeat('T', 40), str_repeat('p', 300)),
                6 => new InputMessage("Tab\there", "New\nline\rcarriage"),
            ],
            validationRows: 100,
        ));
        $writer->addSheet('Lists', [['active', 'Yes'], ['retired', 'No'], ['repair']], new SheetLayout(hidden: true));
        $writer->addSheet('Notes', [[CarbonImmutable::parse('2026-02-03'), CarbonImmutable::parse('2026-02-03 04:05:06')]], new SheetLayout(formats: [0 => 'text', 1 => 'decimal:2']));
    });

    $write('names', false, false, static function (XlsxWriter $writer): void {
        foreach (['Data', 'data', 'DATA', 'Bad[]:*?/\\name', "'quoted'", '', 'A very long sheet name that goes past thirty-one', 'A very long sheet name that goes past thirty-one', 'Čučoriedky a ďatelina ľúbia ťavy'] as $name) {
            $writer->addSheet($name, [['x']]);
        }
    });

    $write('empty', false, false, static function (XlsxWriter $writer): void {});

    $serials = [];

    foreach (['1900-01-01', '1900-02-28', '1900-03-01', '2026-01-15 09:30:15', '9999-12-31 23:59:59', '1904-01-01', '2026-06-30 12:00:00'] as $date) {
        $serials[] = [$date, XlsxWriter::serial(CarbonImmutable::parse($date)), XlsxWriter::serial(CarbonImmutable::parse($date), true)];
    }

    importsContract('xlsx-writer.json', importsContractJson(['workbooks' => $workbooks, 'serials' => $serials]));
});

it('matches the csv contract fixture', function (): void {
    $writes = [];
    $cases = [
        'plain' => [',', true, [['Name', 'Note'], ['Ada', 'x']]],
        'quoting' => [',', false, [['a,b', 'say "hi"', "multi\nline", "cr\rreturn", "tab\tin", 'space in', ' lead', 'trail ', '', null, true, false, 3, 2.5, -0.0]]],
        'semicolon' => [';', true, [['a;b', 'a,b', '1,5', '-5', '-5,25', '1.000,5']]],
        'formulas' => [',', false, [['=SUM(A1)', '+1', '-1', '@x', "\tx", "\rx", '-', '=', "'quoted", '-1.5', '-1,5', '1e5', '-1e5', '1.2.3', '--1']]],
        'unicode' => [';', true, [['Žltý kôň', '日本語', '😀']]],
    ];

    foreach ($cases as $name => [$delimiter, $bom, $rows]) {
        $path = importsContractTemp('csv');
        $writer = new CsvWriter($path, $delimiter, $bom);

        foreach ($rows as $row) {
            $writer->row($row);
        }

        $writer->close();
        $writes[$name] = ['delimiter' => $delimiter, 'bom' => $bom, 'base64' => base64_encode((string) file_get_contents($path))];
        @unlink($path);
    }

    $neutralised = [];

    foreach (['', '0', '-5', '1,5', '-1.25', '=1', '+1', '-x', '@a', "\tz", "\rz", 'plain', "'=x", '1e5', ' =x'] as $value) {
        $neutralised[] = [$value, CsvWriter::neutralise($value)];
    }

    $reads = [];
    $inputs = [
        'simple' => "name,age\nAda,36\nAlan,41\n",
        'crlf' => "name,age\r\nAda,36\r\n",
        'cr_only' => "name;age\rAda;36\rAlan;41",
        'bom' => "\xEF\xBB\xBFname,age\nAda,36\n",
        'sep_hint' => "sep=;\nname;age\nAda;36\n",
        'bom_sep_hint' => "\xEF\xBB\xBFsep=|\r\nname|age\r\nAda|36\r\n",
        'quoted' => "a,b,c\n\"x, y\",\"say \"\"hi\"\"\",\"multi\nline\"\n",
        'after_quote' => "a,b\n\"x\"tail,\"y\" more\n",
        'space_before_quote' => "a,b\n  \"x\",y\n",
        'blank_lines' => "a,b\n\n1,2\n,\n\n3,4\n",
        'unterminated' => "a,b\n\"open,1\n2,3\n",
        'formula_prefix' => "a,b,c,d,e\n'=SUM(A1),'+1,'-1,'@x,'plain\n'\tx,'\rx,',''',x\n",
        'semicolon' => "name;age;city\nAda;36;London\nAlan;41;Wilmslow\n",
        'single_column' => "name\nAda\nAlan\n",
        'ties' => "a,b;c\n1,2;3\n",
        'trailing_empty' => "a,b,,,\n1,,,,\n",
        'no_newline' => "a,b\n1,2",
        'crlf_in_quotes' => "a,b\r\n\"x\r\ny\",z\r\n",
        'utf16' => "\xFF\xFEa\x00,\x00b\x00",
        'invalid_utf8' => "a,b\nx\xC3(,y\n",
        'cp1250' => "meno,mesto\nJ\xE1n,Ko\x9Aice\n",
        'nul' => "a,b\n1\x002,3\n",
        'empty' => '',
        'header_only' => "a,b\n",
        'blank_header' => "\n\na,b\n1,2\n",
        'empty_header_cells' => ",a,,b\n1,2,3,4\n",
    ];

    foreach ($inputs as $name => $content) {
        $path = importsContractTemp('csv');
        file_put_contents($path, $content);
        $reads[$name] = ['base64' => base64_encode($content), 'read' => importsContractRows($path, importsContractOptions())];
        @unlink($path);
    }

    $tooWide = importsContractTemp('csv');
    file_put_contents($tooWide, "a,b,c\n1,2,3,4\n");
    $reads['too_many_columns'] = ['base64' => base64_encode("a,b,c\n1,2,3,4\n"), 'read' => importsContractRows($tooWide, importsContractOptions(3))];
    @unlink($tooWide);

    $sniffs = [];

    foreach ([
        "a,b,c\n1,2,3\n",
        "a;b;c\n1;2;3\n",
        "a;b,c\n1;2,3\n4;5,6\n",
        "name\nAda\n",
        "a,b\n1;2;3\n4;5;6\n",
        "\"x;y\",z\n\"1;2\",3\n",
        "a;b\n1,5;2\n3,5;4\n",
        '',
    ] as $sample) {
        $sniffs[] = [$sample, DelimiterSniffer::sniff($sample, [',', ';'])];
    }

    importsContract('csv.json', importsContractJson(['writes' => $writes, 'neutralised' => $neutralised, 'reads' => $reads, 'sniffs' => $sniffs]));
});

it('matches the xlsx reader contract fixture', function (): void {
    $styles = '<numFmts count="3"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/><numFmt numFmtId="165" formatCode="hh:mm:ss"/><numFmt numFmtId="166" formatCode="0.00"/></numFmts>'
        .'<cellXfs count="6"><xf numFmtId="0"/><xf numFmtId="14"/><xf numFmtId="164"/><xf numFmtId="165"/><xf numFmtId="166"/><xf numFmtId="20"/></cellXfs>';
    $cases = [
        'basic' => XlsxBuilder::make(['Sheet1' => XlsxBuilder::row(1, ['name', 'age']).XlsxBuilder::row(2, ['Ada', 36]).XlsxBuilder::row(4, ['Alan', 41.5])]),
        'shared' => XlsxBuilder::make(
            ['Data' => '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row><row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="s"><v>3</v></c></row>'],
            '<si><t>name</t></si><si><r><t>no</t></r><r><rPr><b/></rPr><t>te</t></r><rPh><t>ignored</t></rPh></si><si><t xml:space="preserve">  spaced  </t></si><si><t>a_x000D_b_x0041_ &amp; &lt;&#233;&#x10D;</t></si>',
        ),
        'types' => XlsxBuilder::make(['T' => '<row r="1"><c r="A1" t="inlineStr"><is><t>h</t></is></c><c r="B1" t="inlineStr"><is><t>i</t></is></c><c r="C1" t="inlineStr"><is><t>j</t></is></c><c r="D1" t="inlineStr"><is><t>k</t></is></c><c r="E1" t="inlineStr"><is><t>l</t></is></c><c r="F1" t="inlineStr"><is><t>m</t></is></c><c r="G1" t="inlineStr"><is><t>n</t></is></c></row>'
            .'<row r="2"><c r="A2" t="b"><v>1</v></c><c r="B2" t="b"><v>0</v></c><c r="C2" t="e"><v>#DIV/0!</v></c><c r="D2" t="str"><v>formula text</v></c><c r="E2"><v>1.5E+3</v></c><c r="F2" t="d"><v>2026-01-15T09:30:00Z</v></c><c r="G2" t="d"><v>2026-01-15</v></c></row>'
            .'<row r="3"><c r="A3" s="1"><v>46037</v></c><c r="B3" s="2"><v>46037.5</v></c><c r="C3" s="3"><v>0.75</v></c><c r="D3" s="4"><v>12.345</v></c><c r="E3" s="5"><v>0.5</v></c><c r="F3"><v>not a number</v></c><c r="G3" s="1"><v>60</v></c></row>'
            .'<row r="4"><c r="A4" s="1"><v>59</v></c><c r="B4" s="1"><v>61</v></c><c r="C4" s="1"><v>1</v></c><c r="D4" s="1"><v>0.999999999</v></c><c r="E4" s="1"><v>2958466</v></c><c r="F4" s="1"><v>-1</v></c><c r="G4"><v>12345678901234567890</v></c></row>'], null, $styles),
        'date1904' => XlsxBuilder::make(['D' => XlsxBuilder::row(1, ['when']).'<row r="2"><c r="A2" s="1"><v>0</v></c></row><row r="3"><c r="A3" s="1"><v>45000.25</v></c></row>'], null, $styles, date1904: true),
        'strict' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['a', 'b']).XlsxBuilder::row(2, ['x', 2])], strict: true),
        'absolute_targets' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['a']).XlsxBuilder::row(2, ['x'])], absoluteTargets: true, upperCaseParts: true),
        'sparse' => XlsxBuilder::make(['S' => '<row r="1"><c r="B1" t="inlineStr"><is><t>b</t></is></c><c r="D1" t="inlineStr"><is><t>d</t></is></c></row><row><c t="inlineStr"><is><t>no ref</t></is></c><c t="inlineStr"><is><t>next</t></is></c></row><row r="5"><c r="C5"><v>3</v></c><c r="E5" t="inlineStr"><is><t></t></is></c></row>']),
        'hidden_first' => XlsxBuilder::make(['Hidden' => ['xml' => XlsxBuilder::row(1, ['h']), 'state' => 'hidden'], 'Visible' => XlsxBuilder::row(1, ['v']).XlsxBuilder::row(2, ['1'])]),
        'chart_first' => XlsxBuilder::make(['Chart' => ['xml' => '', 'chart' => true], 'Data' => XlsxBuilder::row(1, ['c']).XlsxBuilder::row(2, ['2'])]),
        'doctype' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['a'])], doctype: '<!DOCTYPE worksheet [<!ENTITY x "y">]>'),
        'macro' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['a'])], contentType: 'application/vnd.ms-excel.sheet.macroEnabled.main+xml'),
        'no_header' => XlsxBuilder::make(['S' => '']),
        'blank_gap' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['a']).XlsxBuilder::row(2, ['x']).XlsxBuilder::row(20, ['far'])]),
        'header_row_3' => XlsxBuilder::make(['S' => XlsxBuilder::row(1, ['Title']).XlsxBuilder::row(3, ['a', null, 'c']).XlsxBuilder::row(4, ['1', '2', '3'])]),
        'bad_shared_index' => XlsxBuilder::make(['S' => '<row r="1"><c r="A1" t="s"><v>7</v></c></row>'], ['only']),
        'malformed_xml' => XlsxBuilder::make(['S' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c>']),
    ];

    $options = [
        'blank_gap' => importsContractOptions(100, ['maxBlankRows' => 5]),
        'header_row_3' => importsContractOptions(100, ['headerRow' => 3]),
        'shared' => importsContractOptions(100, ['sheet' => 'Data']),
        'types' => importsContractOptions(100, ['timezone' => 'Europe/Bratislava']),
    ];

    $reads = [];

    foreach ($cases as $name => $path) {
        file_put_contents($path, importsContractStableZip((string) file_get_contents($path)));
        $reads[$name] = ['base64' => base64_encode((string) file_get_contents($path)), 'read' => importsContractRows($path, $options[$name] ?? importsContractOptions())];
        @unlink($path);
    }

    importsContract('xlsx-reader.json', importsContractJson($reads));
});

it('matches the values contract fixture', function (): void {
    $plain = [];

    foreach (['1.2345E+3', '5.0', '-0', '0.000', '+12', '.5', '5.', '1e-3', '-1.5e2', '00012.3400', '1e401', '1e400', 'abc', '', '.', '1.2.3', ' 7 ', '12345678901234567890.123'] as $value) {
        $plain[] = [$value, Numbers::plain($value)];
    }

    $parse = [];

    foreach (['1 234,5', '1,234.5', '1.234,5', '1,5', '1.5', '1,234', '1.234', '1,234,567', '1.234.567', '1.2.3', '12,34,56', "1\u{00A0}234", "1'234.5", '-1,5', '+1.5e3', 'abc', '', '1,2345', '0,5', '1.234.567,89', '1,234,567.89'] as $value) {
        $parse[] = [$value, Numbers::parse($value, 'en'), Numbers::parse($value, 'sk')];
    }

    $round = [];

    foreach ([['0.30000000000000004', 2], ['1.005', 2], ['-1.005', 2], ['9.995', 2], ['-0.004', 2], ['99.5', 0], ['123', 3], ['1e-7', 4], ['0.5', 0], ['-0.5', 0], ['abc', 2]] as [$value, $scale]) {
        $round[] = [$value, $scale, Numbers::round($value, $scale)];
    }

    $headers = [];

    foreach (['Inventárne č. *', 'Asset Tag (required)', 'E-mail (povinné)', '  Serial  number ', 'Ľúbica', 'Straße', 'Zürich', 'Œuvre', '日本', '__x__', '', null, 'Cena (€)', 'Dátum nákupu*'] as $header) {
        $headers[] = [$header, HeaderNormalizer::normalize($header)];
    }

    $similar = [];

    foreach ([['asset_tag', 'asset_tags'], ['serial', 'serial_number'], ['name', 'nmae'], ['', 'x'], ['abc', 'abc'], ['purchased_on', 'purchase_date'], ['vendor', 'vendr_name']] as [$a, $b]) {
        similar_text($a, $b, $percent);
        $similar[] = [$a, $b, similar_text($a, $b), round($percent / 100, 4)];
    }

    $references = [];

    foreach (['A1', 'Z9', 'AA10', '$XFD$1', 'a5', '1A', 'ABCD1'] as $reference) {
        $references[] = [$reference, CellReference::column($reference), CellReference::row($reference)];
    }

    $letters = [];

    foreach ([0, 25, 26, 51, 701, 702, 16383] as $index) {
        $letters[] = [$index, CellReference::letters($index)];
    }

    $formats = [];

    foreach ([[14, null], [22, null], [23, null], [45, null], [164, 'yyyy-mm-dd'], [164, 'hh:mm:ss'], [164, '[h]:mm'], [164, '0.00'], [164, '"date"0'], [164, '\d0'], [164, 'mm:ss;@'], [164, '0;[Red]yyyy'], [164, '[$-409]mmm d'], [164, '_mmm'], [164, 'General']] as [$id, $code]) {
        $formats[] = [$id, $code, NumberFormat::isDate($id, $code), NumberFormat::isTimeOnly($id, $code)];
    }

    $serials = [];

    foreach (['1', '59', '60', '61', '46037', '46037.5', '0.999994', '0.9999999', '2958465.99999', '2958466', '-1', 'x', '45000.123456'] as $serial) {
        $serials[] = [$serial, SerialDate::toDate($serial, false, 'Europe/Bratislava')?->format('Y-m-d H:i:s'), SerialDate::toDate($serial, true, 'UTC')?->format('Y-m-d H:i:s')];
    }

    $slugs = [];

    foreach (['Assets', 'Majetok', 'Inventárne čísla', 'People & Teams', '  ', 'Čučoriedky_a ďatelina'] as $label) {
        $slugs[] = [$label, Str::slug($label), Str::limit($label, 4, '')];
    }

    $normalizer = new CellNormalizer('sk', 'Europe/Bratislava', 20, ['Y-m-d', 'd.m.Y', 'j.n.Y', 'j. n. Y'], ['Y-m-d H:i:s', 'Y-m-d H:i', 'd.m.Y H:i', 'j.n.Y H:i'], false, 'UTC');
    $english = new CellNormalizer('en', 'UTC', 20, ['Y-m-d', 'd.m.Y', 'j.n.Y', 'j. n. Y'], ['Y-m-d H:i:s', 'Y-m-d H:i', 'd.m.Y H:i', 'j.n.Y H:i'], true, 'UTC');
    $fields = [
        'text' => Field::text('t'),
        'integer' => Field::integer('i'),
        'decimal' => Field::decimal('d', 2),
        'boolean' => Field::boolean('b')->trueValues('ok')->falseValues('nope'),
        'date' => Field::date('dt')->formats('m/d/Y'),
        'datetime' => Field::dateTime('dtt'),
        'email' => Field::email('e'),
        'choice' => Field::choice('c')->options(['active' => ['en' => 'Active', 'sk' => 'Aktívny'], '01' => 'Code one', 'x' => 'Ex']),
        'defaulted' => Field::text('df')->default('fallback'),
    ];
    $cells = [
        ['text', '  hello  '], ['text', "\u{00A0}\u{200B}nbsp\u{FEFF}"], ['text', ''], ['text', '   '], ['text', str_repeat('x', 21)], ['text', 'Žltý kôň'],
        ['number', '1.50'], ['number', '1E+3'], ['boolean', true], ['date', '2026-01-15 00:00:00'], ['date', '2026-01-15 09:30:00'], ['error', '#N/A'],
        ['text', '1 234,5'], ['text', '1,234.5'], ['text', '42'], ['text', '9223372036854775808'], ['text', '1,5'], ['text', '12abc'],
        ['text', 'ano'], ['text', 'Áno'], ['text', 'yes'], ['text', 'nie'], ['text', 'OK'], ['text', 'Nope'], ['text', 'maybe'], ['number', '1'], ['number', '0'],
        ['text', '15.01.2026'], ['text', '5.1.2026'], ['text', '5. 1. 2026'], ['text', '2026-02-31'], ['text', '01/15/2026'], ['text', '2026-01-15 09:30'], ['text', '15.01.2026 09:30'], ['number', '46037'], ['number', '46037.75'], ['text', '46037'], ['number', '0.5'],
        ['text', 'Jane@Example.COM'], ['text', 'aktívny'], ['text', 'ACTIVE'], ['text', '01'], ['number', '1'], ['text', 'unknown'], ['text', 'ex'],
    ];
    $normalized = [];

    foreach ($fields as $type => $field) {
        foreach ($cells as [$kind, $raw]) {
            foreach (['sk' => $normalizer, 'en' => $english] as $locale => $instance) {
                // A reader builds date cells in the session timezone, as the normaliser reads them.
                $cell = match ($kind) {
                    'text' => Cell::text($raw),
                    'number' => Cell::number($raw),
                    'boolean' => Cell::boolean($raw),
                    'date' => Cell::date(CarbonImmutable::parse($raw, $locale === 'sk' ? 'Europe/Bratislava' : 'UTC')),
                    'error' => Cell::error($raw),
                };
                $coerced = $instance->normalize($field, $cell);
                $value = $coerced->value;
                $normalized[] = [
                    $type, $kind, is_bool($raw) ? ($raw ? 'TRUE' : 'FALSE') : $raw, $locale,
                    $coerced->error,
                    $coerced->params,
                    match (true) {
                        $value instanceof CarbonImmutable => $value->format('Y-m-d H:i:s e'),
                        default => $value,
                    },
                ];
            }
        }
    }

    importsContract('values.json', importsContractJson([
        'plain' => $plain,
        'parse' => $parse,
        'round' => $round,
        'headers' => $headers,
        'similar' => $similar,
        'references' => $references,
        'letters' => $letters,
        'formats' => $formats,
        'serials' => $serials,
        'slugs' => $slugs,
        'normalized' => $normalized,
    ]));
});

it('matches the templates contract fixture', function (): void {
    $templates = [];

    foreach (['assets', 'people'] as $importer) {
        foreach (['en', 'sk'] as $locale) {
            foreach ([TemplateFormat::Csv, TemplateFormat::Xlsx] as $format) {
                $template = app(BuildTemplateAction::class)->execute($importer, $format, $locale);
                $path = $template->toTemporaryFile();
                $templates[$importer.'.'.$locale.'.'.$format->value] = [
                    'filename' => $template->filename,
                    'content' => $format === TemplateFormat::Csv ? base64_encode((string) file_get_contents($path)) : importsContractParts($path),
                ];
                @unlink($path);
            }
        }
    }

    importsContract('templates.json', importsContractJson($templates));
});
