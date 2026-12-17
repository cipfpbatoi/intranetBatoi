<?php

declare(strict_types=1);

namespace Intranet\Sao;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Exception\StaleElementReferenceException;
use Facebook\WebDriver\WebDriverBy;
use Facebook\WebDriver\WebDriverKeys;
use Facebook\WebDriver\WebDriverWait;
use Intranet\Application\AlumnoFct\ItacaFctImportRecord;
use Intranet\Application\AlumnoFct\ItacaFePlacement;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Lector de FE d'ITACA. Només navega, cerca i consulta Ver Detalle. */
class ItacaFeReader
{
    /** Últim pas de lectura, sense dades de registres ni credencials. */
    private string $stage = 'navigation';

    /** Comprovació opcional del límit del lot entre operacions de navegador. */
    private $ensureActive = null;

    /** Retorna únicament el codi del pas actual per a diagnòstic. */
    public function stage(): string
    {
        return $this->stage;
    }
    public function __construct(private RemoteWebDriver $driver)
    {
    }

    /**
     * Llig candidats i valida el NIF del tutor abans d'acceptar-los.
     *
     * @param callable(string): ?string|null $resolveCycle Resol o omet el cicle del candidat.
     * @param callable(): void|null $ensureActive Interromp lots caducats abans de perdre la reserva.
     * @return array{records: list<ItacaFctImportRecord>, warnings: list<string>, omitted?: int}
     */
    public function read(string $dni, string $surname, ?callable $resolveCycle = null, bool $verifyBeforeCycle = false, ?callable $ensureActive = null): array
    {
        $this->ensureActive = $ensureActive;
        if (trim($dni) === '' || trim($surname) === '') {
            throw new RuntimeException('Cal identificar el professor autenticat.');
        }
        $this->stage = 'navigation_management';
        $this->clickText('a', 'Gestión');
        $this->stage = 'navigation_training';
        $this->clickText('a', 'Formación');
        $this->stage = 'formation_grid';
        $this->grid('Tutor/a');
        $this->stage = 'tutor_filter';
        $this->clickText('button', 'Búsqueda avanzada');
        $filter = $this->visible('.z-auxhead > th:nth-child(5) input');
        $filter->clear();
        $filter->sendKeys($surname)->sendKeys(WebDriverKeys::TAB);
        $this->clickText('button', 'Buscar');
        $this->stage = 'reading_candidates';
        $records = $warnings = $seenPages = $cycles = [];
        $cycleFor = function (string $name) use ($resolveCycle, &$cycles): ?string {
            $key = \Intranet\Application\AlumnoFct\ItacaFeCycleResolver::key($name);
            if (!array_key_exists($key, $cycles)) {
                $cycles[$key] = $resolveCycle($name);
            }
            return $cycles[$key];
        };
        $omitted = 0;
        for ($page = 0; $page < 1000; $page++) {
            $grid = $this->grid('Tutor/a');
            $rows = $grid->findElements(WebDriverBy::cssSelector('.z-listitem'));
            $fingerprint = hash('sha256', $grid->getText());
            if (isset($seenPages[$fingerprint])) {
                throw new RuntimeException('La paginació ha repetit una pàgina; lectura incompleta.');
            }
            $seenPages[$fingerprint] = true;
            $count = count($rows);
            for ($index = 0; $index < $count; $index++) {
                try {
                    $row = $this->grid('Tutor/a')->findElements(WebDriverBy::cssSelector('.z-listitem'))[$index];
                    $cells = $row->findElements(WebDriverBy::cssSelector('td'));
                    $source = [
                        'cicle' => $cells[2]->getText(), 'data_inici' => $cells[5]->getText(),
                        'data_fi' => $cells[6]->getText(), 'tipus' => $cells[7]->getText(),
                        'autoritzacio' => $cells[8]->getText(), 'hores_previstes' => $cells[11]->getText(),
                    ];
                    $cycleId = null;
                    if ($resolveCycle !== null && !$verifyBeforeCycle) {
                        $this->stage = 'cycle_resolution';
                        $cycleId = $cycleFor($source['cicle']);
                        if ($cycleId === null) {
                            $omitted++;
                            continue;
                        }
                    }
                    $this->stage = 'formation_detail';
                    $this->detail($row);
                    try {
                        $this->stage = 'tutor_nif';
                        if (self::document($this->field('NIF')) !== self::document($dni)) {
                            continue;
                        }
                        if ($resolveCycle !== null && $verifyBeforeCycle) {
                            $this->stage = 'cycle_resolution';
                            $cycleId = $cycleFor($source['cicle']);
                            if ($cycleId === null) {
                                $omitted++;
                                continue;
                            }
                        }
                        $this->stage = 'student_nia';
                        $source['nia'] = $this->field('NIA');
                        $this->stage = 'placements';
                        $source['estades'] = $this->placements();
                        $this->stage = 'record_validation';
                        $record = ItacaFctImportRecord::fromItaca($source);
                        $records[] = $cycleId === null ? $record : $record->withLocalCycle($cycleId);
                    } finally {
                        $this->visible('button[title="Vuelve a la pantalla anterior"]')->click();
                        $this->idle();
                    }
                } catch (Throwable $exception) {
                    if ($this->stage === 'cycle_resolution') {
                        throw $exception;
                    }
                    $warnings[] = 'Lectura interrompuda en el pas '.$this->stage.'. No s’ha persistit cap dada.';
                    if ($this->stage === 'record_validation' && $exception instanceof InvalidArgumentException) {
                        // El contracte retorna missatges de camps, mai valors del registre.
                        $warnings[] = $exception->getMessage();
                    }
                    return compact('records', 'warnings');
                }
            }
            $this->stage = 'pagination';
            $controls = $this->pagingControls($this->grid('Tutor/a'));
            if ($controls === null) {
                return $this->withCompanyDetails($records) + ['omitted' => $omitted];
            }
            [$next, $input] = $controls;
            if ($count === 0 || $next->getAttribute('disabled') !== null || $next->getAttribute('aria-disabled') === 'true') {
                return $this->withCompanyDetails($records) + ['omitted' => $omitted];
            }
            $oldPage = $input->getAttribute('value');
            $next->click();
            $this->idle();
            if ($this->pagingControls($this->grid('Tutor/a'))[1]->getAttribute('value') === $oldPage) {
                throw new RuntimeException('La pàgina de formacions no ha avançat; lectura incompleta.');
            }
        }
        throw new RuntimeException('S’ha superat el límit de pàgines de lectura.');
    }

    /** @return list<array<string, string>> */
    private function placements(): array
    {
        $this->stage = 'placements_tab';
        $this->clickText('.z-tab-text', 'Periodos');
        $this->stage = 'placements_grid';
        $count = count($this->grid('Periodo')->findElements(WebDriverBy::cssSelector('.z-listitem')));
        $result = [];
        for ($i = 0; $i < $count; $i++) {
            $row = $this->grid('Periodo')->findElements(WebDriverBy::cssSelector('.z-listitem'))[$i];
            $cells = $row->findElements(WebDriverBy::cssSelector('td'));
            $placement = ['data_inici' => $cells[2]->getText(), 'data_fi' => $cells[3]->getText(),
                'hores' => $cells[5]->getText(), 'centre_treball' => $cells[6]->getText()];
            $this->stage = 'placement_detail';
            $this->detail($row);
            try {
                $this->stage = 'placement_company';
                $placement['cif_empresa'] = $this->field('CIF');
                $placement['nom_empresa'] = $this->field('Empresa');
                $placement['centre'] = $this->fields(['localidad' => 'Localidad']);
                $this->stage = 'placement_instructor';
                $placement['nif_instructor'] = $this->field('NIF');
                $result[] = $placement;
            } finally {
                $this->stage = 'placement_close';
                $this->visible('.z-window-modal .z-window-close')->click();
                $this->idle();
            }
        }
        return $result;
    }

    /** Amplia les estades amb les fitxes de consulta, sense guardar dades ni fitxers. */
    private function withCompanyDetails(array $records): array
    {
        $warnings = [];
        $companies = [];
        $wanted = [];
        foreach ($records as $record) {
            foreach ($record->estades as $placement) {
                $wanted[self::document($placement->cifEmpresa)][] = $placement;
            }
        }
        try {
            foreach ($wanted as $cif => $placements) {
                $this->stage = 'company_search';
                $companies[$cif] = $this->companyDetails($placements[0]->cifEmpresa, $placements);
            }
            $result = [];
            foreach ($records as $record) {
                $placements = [];
                foreach ($record->estades as $placement) {
                    $data = $companies[self::document($placement->cifEmpresa)];
                    $matches = array_values(array_filter($data['centres'], fn ($centre) =>
                        $this->text($centre['nombre']) === $this->text($placement->centreTreball)));
                    if (count($matches) !== 1) {
                        throw new RuntimeException('Centre d’ITACA absent o ambigu dins de l’empresa.');
                    }
                    $centre = $matches[0] ?? [];
                    $placements[] = $placement->withCompanyDetails($data['cif_fiscal'], $data['nom_empresa'], [
                        'empresa' => $data['empresa'], 'centre' => $centre['data'] ?? [],
                        'nom_centre_verificat' => $centre['nombre'],
                        'codi_centre' => $centre['code'] ?? null,
                        'instructor' => $data['instructors'][self::document($placement->nifInstructor)] ?? [],
                    ]);
                }
                $result[] = $record->withPlacements($placements);
            }

            return ['records' => $result, 'warnings' => []];
        } catch (Throwable) {
            $warnings[] = 'Lectura de fitxes incompleta en el pas '.$this->stage.'. No s’ha persistit cap dada.';

            return compact('records', 'warnings');
        }
    }

    /** Consulta empresa, centres i només els instructors necessaris per a les FE llegides. */
    private function companyDetails(string $cif, array $placements): array
    {
        $this->clickText('a', 'Gestión');
        $this->clickText('a', 'Empresas');
        $this->clickText('button', 'Búsqueda avanzada');
        $administrative = preg_match('/^GVA\d+$/', self::document($cif)) === 1;
        if ($administrative) {
            $names = array_unique(array_map(fn ($placement) => $this->text($placement->nomEmpresa ?? ''), $placements));
            if (count($names) !== 1 || reset($names) === '') {
                throw new RuntimeException('Nom d’empresa administrativa absent o contradictori.');
            }
            $this->searchCompany('Empresa', $placements[0]->nomEmpresa);
        } else {
            $this->searchCompany('CIF', $cif);
        }
        $data = ['cif_fiscal' => null, 'nom_empresa' => null, 'empresa' => [], 'centres' => [], 'instructors' => []];
        $found = 0;
        $this->walkRows('CIF', function ($row) use ($cif, $placements, $administrative, &$data, &$found): void {
            $cells = $row->findElements(WebDriverBy::cssSelector('td'));
            $fiscal = self::document($cells[1]->getText());
            if ($administrative) {
                if ($this->text($cells[2]->getText()) !== $this->text($placements[0]->nomEmpresa)) {
                    return;
                }
                if (!preg_match('/^(?:[A-Z]\d{7}[A-Z0-9]|\d{8}[A-Z]|[XYZ]\d{7}[A-Z])$/', $fiscal)) {
                    throw new RuntimeException('CIF fiscal de la fitxa administrativa no verificable.');
                }
            } elseif ($fiscal !== self::document($cif)) {
                return;
            }
            if (++$found > 1) {
                throw new RuntimeException('CIF d’empresa ambigu en ITACA.');
            }
            $data['cif_fiscal'] = $fiscal;
            $data['nom_empresa'] = $cells[2]->getText();
            $this->detail($row);
            try {
                $this->stage = 'company_fields';
                $data['empresa'] = $this->fields([
                    'nombre' => 'Nombre', 'direccion' => 'Dirección', 'localidad' => 'Localidad',
                    'telefono' => 'Teléfono', 'email' => 'Correo Electrónico',
                ], 'Datos de la Empresa');
                $this->clickText('.z-tab-text', 'Centro de Trabajo');
                $names = array_map(fn ($placement) => $this->text($placement->centreTreball), $placements);
                $this->walkRows('Centro de Trabajo', function ($centreRow) use (&$data, $names, $administrative, $cif, $placements): void {
                    $cells = $centreRow->findElements(WebDriverBy::cssSelector('td'));
                    if (!in_array($this->text($cells[1]->getText()), $names, true)) {
                        return;
                    }
                    $this->stage = 'company_centre_detail';
                    $this->detail($centreRow);
                    try {
                        $centre = [
                            'nombre' => $this->field('Nombre'), 'code' => $this->field('Código'),
                            'data' => $this->fields([
                                'direccion' => 'Dirección', 'localidad' => 'Localidad', 'telefono' => 'Teléfono',
                                'email' => 'Correo Electrónico',
                            ]),
                        ];
                        if ($administrative) {
                            foreach ($placements as $placement) {
                                if ($this->text($placement->centreTreball) !== $this->text($centre['nombre'])) {
                                    continue;
                                }
                                $this->verifyAdministrativeCentre($cif, $placement, $centre);
                            }
                        }
                        $data['centres'][] = $centre;
                    } finally {
                        $this->visible('.z-window-modal .z-window-close')->click();
                        $this->idle();
                    }
                });
                $this->clickText('.z-tab-text', 'Usuarios');
                $documents = array_map(fn ($placement) => self::document($placement->nifInstructor), $placements);
                $this->walkRows('NIF', function ($userRow) use (&$data, $documents): void {
                    $cells = $userRow->findElements(WebDriverBy::cssSelector('td'));
                    $nif = self::document($cells[1]->getText());
                    if (!in_array($nif, $documents, true)) {
                        return;
                    }
                    $this->stage = 'company_instructor_detail';
                    $this->driver->action()->contextClick($userRow)->perform();
                    $this->clickText('.z-menuitem-text', 'Detalle');
                    try {
                        $instructor = $this->fields([
                            'name' => 'Nombre', 'first' => 'Primer Apellido', 'second' => 'Segundo Apellido',
                            'telefono' => 'Teléfono', 'email' => 'Correo Electrónico',
                        ]);
                        $instructor['surnames'] = trim(($instructor['first'] ?? '').' '.($instructor['second'] ?? ''));
                        unset($instructor['first'], $instructor['second']);
                        if (isset($data['instructors'][$nif]) && $data['instructors'][$nif] !== $instructor) {
                            throw new RuntimeException('Dades d’instructor contradictòries en ITACA.');
                        }
                        $data['instructors'][$nif] = $instructor;
                    } finally {
                        $this->visible('.z-window-modal .z-window-close')->click();
                        $this->idle();
                    }
                });
            } finally {
                $this->visible('button[title="Vuelve a la pantalla anterior"]')->click();
                $this->idle();
            }
        });

        if ($found !== 1) {
            throw new RuntimeException('No s’ha pogut resoldre la fitxa d’empresa pel CIF en ITACA.');
        }

        return $data;
    }

    /** Neteja els dos filtres d'identitat abans de cercar una fitxa candidata en ITACA. */
    private function searchCompany(string $header, string $value): void
    {
        foreach (['CIF', 'Empresa'] as $field) {
            $grid = $this->grid('CIF');
            $index = $this->driver->executeScript(<<<'JS'
return [...arguments[0].querySelectorAll('.z-listheader-content')]
    .findIndex(e=>e.textContent.trim()===arguments[1]);
JS, [$grid, $field]);
            if (!is_int($index) || $index < 0) {
                throw new RuntimeException('Capçalera de cerca d’empresa absent.');
            }
            $filters = array_values(array_filter($grid->findElements(WebDriverBy::cssSelector(
                '.z-auxhead > th:nth-child('.($index + 1).') input'
            )), fn ($input) => $input->isDisplayed()));
            if (count($filters) !== 1) {
                throw new RuntimeException('Filtre d’empresa absent o ambigu.');
            }
            $filters[0]->clear();
            if ($field === $header) {
                $filters[0]->sendKeys($value);
            }
            $filters[0]->sendKeys(WebDriverKeys::TAB);
            $this->idle();
        }
        $this->clickText('button', 'Buscar');
    }

    /** Verifica el vincle administratiu amb codi estable, nom i localitat del període. */
    private function verifyAdministrativeCentre(string $cif, ItacaFePlacement $placement, array $centre): void
    {
        $prefix = preg_quote(self::document($cif), '/');
        $sourceLocality = $placement->centre['localidad'] ?? '';
        $locality = $centre['data']['localidad'] ?? '';
        if (preg_match('/^'.$prefix.'-[0-9]+$/D', $centre['code']) !== 1
            || $this->text($placement->centreTreball) !== $this->text($centre['nombre'])
            || $sourceLocality === '' || $locality === ''
            || $this->text($sourceLocality) !== $this->text($locality)) {
            throw new RuntimeException('No es pot verificar el centre de l’empresa administrativa.');
        }
    }

    /** Recorre una graella de consulta i valida que cada avanç de pàgina siga real. */
    private function walkRows(string $header, callable $consume): void
    {
        $seen = [];
        for ($page = 0; $page < 1000; $page++) {
            $grid = $this->grid($header);
            $fingerprint = hash('sha256', $grid->getText());
            if (isset($seen[$fingerprint])) {
                throw new RuntimeException('Pàgina de fitxes repetida en ITACA.');
            }
            $seen[$fingerprint] = true;
            $count = count($grid->findElements(WebDriverBy::cssSelector('.z-listitem')));
            for ($i = 0; $i < $count; $i++) {
                $consume($this->grid($header)->findElements(WebDriverBy::cssSelector('.z-listitem'))[$i]);
            }
            if ($count === 0) {
                return;
            }
            $controls = $this->pagingControls($this->grid($header));
            if ($controls === null) {
                return;
            }
            [$next, $input] = $controls;
            if ($next->getAttribute('disabled') !== null || $next->getAttribute('aria-disabled') === 'true') {
                return;
            }
            $oldPage = $input->getAttribute('value');
            $next->click();
            $this->idle();
            if ($this->pagingControls($this->grid($header))[1]->getAttribute('value') === $oldPage) {
                throw new RuntimeException('La pàgina de fitxes no ha avançat.');
            }
        }
        throw new RuntimeException('Límit de pàgines de fitxes superat.');
    }

    /** Acota el paginador al contenidor immediat de la graella, mai a tota la pàgina. */
    private function pagingControls(mixed $grid): ?array
    {
        $container = $grid->findElement(WebDriverBy::xpath('..'));
        $pagers = array_values(array_filter(
            $container->findElements(WebDriverBy::cssSelector('.z-paging')),
            fn ($element) => $element->isDisplayed()
        ));
        if ($pagers === []) {
            return null;
        }
        $grids = array_filter($container->findElements(WebDriverBy::cssSelector('.z-listbox')),
            fn ($element) => $element->isDisplayed());
        if (count($pagers) !== 1 || count($grids) !== 1) {
            throw new RuntimeException('Paginador de graella absent o ambigu.');
        }
        $controls = [];
        foreach (['.z-paging-next', '.z-paging-input'] as $selector) {
            $matches = array_values(array_filter($pagers[0]->findElements(WebDriverBy::cssSelector($selector)),
                fn ($element) => $element->isDisplayed()));
            if (count($matches) !== 1) {
                throw new RuntimeException('Control de paginació absent o ambigu.');
            }
            $controls[] = $matches[0];
        }

        return $controls;
    }

    /** Retorna només els camps informats i inequívocs, sense valors per defecte. */
    private function fields(array $labels, ?string $group = null): array
    {
        $data = [];
        foreach ($labels as $key => $label) {
            try {
                $data[$key] = $this->field($label, $group);
            } catch (RuntimeException) {
                // Un camp absent queda sense informar i l'alta el validarà si el necessita.
            }
        }

        return $data;
    }

    /** Comparació de denominacions entre consultes, independent de caixa i accents. */
    private function text(string $value): string
    {
        return Str::lower(Str::ascii(preg_replace('/\s+/u', ' ', trim($value)) ?? $value));
    }

    /** Consulta un camp per etiqueta i rebutja extraccions ambigües. */
    private function field(string $label, ?string $group = null): string
    {
        $value = $this->driver->executeScript(<<<'JS'
const visible = e => !!e.getClientRects().length;
const modal = [...document.querySelectorAll('.z-window-modal')].filter(visible).pop();
let root = modal || document;
if(arguments[1]) {
    const groups=[...root.querySelectorAll('.z-groupbox')].filter(e=>visible(e)&&
        e.querySelector('.z-groupbox-title,.z-caption-content')?.textContent.trim()===arguments[1]);
    if(groups.length!==1) return null;
    root=groups[0];
}
const labels = [...root.querySelectorAll('.z-label,label')].filter(e=>visible(e)&&e.textContent.trim()===arguments[0]);
if(labels.length!==1) return null;
const box = labels[0].parentElement.parentElement;
const inputs = [...box.querySelectorAll('input')].filter(visible);
if(inputs.length===1) return inputs[0].value;
const texts = [...box.querySelectorAll('.z-label')].filter(e=>visible(e)&&e!==labels[0]);
return texts.length===1 ? texts[0].textContent.trim() : null;
JS, [$label, $group]);
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Camp de detall absent o ambigu.');
        }
        return trim($value);
    }

    /** Localitza la graella visible per una capçalera estable. */
    private function grid(string $header): mixed
    {
        $this->idle();
        return (new WebDriverWait($this->driver, 20, 250))->until(function () use ($header) {
        foreach ($this->driver->findElements(WebDriverBy::cssSelector('.z-listbox')) as $grid) {
            if (!$grid->isDisplayed()) {
                continue;
            }
            foreach ($grid->findElements(WebDriverBy::cssSelector('.z-listheader-content')) as $cell) {
                if (trim((string) $cell->getDomProperty('textContent')) === $header) {
                    return $grid;
                }
            }
        }
        return null;
        });
    }

    /** Selecciona únicament Ver Detalle del contextual. */
    private function detail(mixed $row): void
    {
        $this->driver->action()->contextClick($row)->perform();
        $this->clickText('.z-menuitem-text', 'Ver Detalle');
    }

    /** Prem un control visible amb text exacte. */
    private function clickText(string $selector, string $text): void
    {
        (new WebDriverWait($this->driver, 15, 250))->until(function () use ($selector, $text) {
            try {
                foreach ($this->driver->findElements(WebDriverBy::cssSelector($selector)) as $element) {
                    $content = preg_replace('/\s+/u', ' ', trim((string) $element->getDomProperty('textContent')));
                    if ($element->isDisplayed() && $content === $text) {
                        $element->click();
                        return true;
                    }
                }
            } catch (StaleElementReferenceException) {
                // ZK pot reconstruir el menú mentre s'està localitzant.
                return false;
            }
            return false;
        });
        $this->idle();
    }

    /** Retorna un control visible, descartant els clons ocults de ZK. */
    private function visible(string $selector): mixed
    {
        return (new WebDriverWait($this->driver, 15, 250))->until(function () use ($selector) {
            foreach ($this->driver->findElements(WebDriverBy::cssSelector($selector)) as $element) {
                if ($element->isDisplayed()) {
                    return $element;
                }
            }
            return null;
        });
    }

    /** Espera la finalització de les peticions ZK. */
    private function idle(): void
    {
        if ($this->ensureActive !== null) {
            ($this->ensureActive)();
        }
        (new WebDriverWait($this->driver, 20, 250))->until(fn () => $this->driver->executeScript(
            'return document.readyState === "complete" && !(window.zAu && typeof zAu.processing === "function" && zAu.processing());'
        ));
    }

    /** Normalitza el document del tutor per a comparació exacta. */
    public static function document(string $value): string
    {
        return ItacaFePlacement::document($value);
    }
}
