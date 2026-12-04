<?php

namespace Tests\Unit\Sao;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Intranet\Sao\ItacaFeReader;
use Intranet\Application\AlumnoFct\ItacaFePlacement;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** Comprova la navegació del lector sense accedir a dades d'ITACA. */
class ItacaFeReaderTest extends TestCase
{
    /** La verificació administrativa exigix simultàniament codi, nom i localitat. */
    public function test_verifica_el_centre_administratiu_sense_acceptar_sols_el_nom(): void
    {
        $placement = ItacaFePlacement::fromItaca([
            'cif_empresa' => 'GVA0001', 'centre_treball' => 'Centre de Proves',
            'nif_instructor' => '12345678Z', 'data_inici' => '2026-03-01',
            'data_fi' => '2026-04-30', 'hores' => '100', 'centre' => ['localidad' => 'Alcoi'],
        ]);
        $reader = new ItacaFeReader(Mockery::mock(RemoteWebDriver::class));
        $method = new ReflectionMethod($reader, 'verifyAdministrativeCentre');
        $centre = ['code' => 'GVA0001-1', 'nombre' => ' CENTRE DE PROVES ', 'data' => ['localidad' => 'ALCOI']];
        $method->invoke($reader, 'GVA0001', $placement, $centre);
        $this->addToAssertionCount(1);
        foreach ([['code' => 'GVA0002-1'], ['code' => 'GVA0001X1'], ['nombre' => 'Un altre'], ['data' => ['localidad' => 'Alacant']], ['data' => []]] as $changes) {
            try {
                $method->invoke($reader, 'GVA0001', $placement, array_replace($centre, $changes));
                $this->fail('Un centre sense totes les coincidències ha de ser rebutjat.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('verificar', $exception->getMessage());
            }
        }
    }
    /** Una graella sense paginador propi no ha de consumir el de la pantalla exterior. */
    public function test_no_reutilitza_paginadors_aliens_a_la_graella(): void
    {
        $container = Mockery::mock(RemoteWebElement::class);
        $container->shouldReceive('findElements')->once()->andReturn([]);
        $grid = Mockery::mock(RemoteWebElement::class);
        $grid->shouldReceive('findElement')->once()->andReturn($container);
        $driver = Mockery::mock(RemoteWebDriver::class);
        $this->assertNull((new ReflectionMethod(ItacaFeReader::class, 'pagingControls'))->invoke(
            new ItacaFeReader($driver), $grid
        ));
    }

    /** Dos paginadors dins del mateix contenidor són un error, no una tria del primer. */
    public function test_rebutja_paginacio_ambigua(): void
    {
        $pager = Mockery::mock(RemoteWebElement::class);
        $pager->shouldReceive('isDisplayed')->twice()->andReturn(true);
        $grid = Mockery::mock(RemoteWebElement::class);
        $grid->shouldReceive('isDisplayed')->once()->andReturn(true);
        $container = Mockery::mock(RemoteWebElement::class);
        $container->shouldReceive('findElements')->twice()->andReturn([$pager, $pager], [$grid]);
        $grid->shouldReceive('findElement')->once()->andReturn($container);
        $this->expectException(\RuntimeException::class);
        (new ReflectionMethod(ItacaFeReader::class, 'pagingControls'))->invoke(
            new ItacaFeReader(Mockery::mock(RemoteWebDriver::class)), $grid
        );
    }
    /** El farciment d'ITACA no canvia el DNI, però es conserven zeros vàlids. */
    public function test_normalitza_el_zero_addicional_sense_alterar_dni_o_nie(): void
    {
        $this->assertSame('12345678Z', ItacaFeReader::document('012345678Z'));
        $this->assertSame('01234567L', ItacaFeReader::document('01234567L'));
        $this->assertSame('X1234567L', ItacaFeReader::document(' x-1234567l '));
        $this->assertSame('Y1234567L', ItacaFeReader::document('Y01234567L'));
        $this->assertSame('X0123456L', ItacaFeReader::document('X0123456L'));
        $this->assertSame('GVA0001', ItacaFeReader::document('GVA0001'));
        $this->assertNotSame(ItacaFeReader::document('012345678Z'), ItacaFeReader::document('12345679Z'));
    }

    /** Les majúscules aplicades per CSS no alteren la identificació de capçaleres. */
    public function test_localitza_la_graella_amb_el_text_original_de_capcalera(): void
    {
        $header = Mockery::mock(RemoteWebElement::class);
        $header->shouldReceive('getDomProperty')->with('textContent')->once()->andReturn('Tutor/a');
        $grid = Mockery::mock(RemoteWebElement::class);
        $grid->shouldReceive('isDisplayed')->once()->andReturn(true);
        $grid->shouldReceive('findElements')->once()->andReturn([$header]);
        $driver = Mockery::mock(RemoteWebDriver::class);
        $driver->shouldReceive('executeScript')->once()->andReturn(true);
        $driver->shouldReceive('findElements')->once()->andReturn([$grid]);

        $method = new ReflectionMethod(ItacaFeReader::class, 'grid');
        $this->assertSame($grid, $method->invoke(new ItacaFeReader($driver), 'Tutor/a'));
    }

    /** Allibera els dobles de WebDriver. */
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /** El text del menú és una propietat DOM i pot diferir del text visible. */
    public function test_obri_gestio_amb_la_propietat_dom_del_text(): void
    {
        $menu = Mockery::mock(RemoteWebElement::class);
        $menu->shouldReceive('isDisplayed')->once()->andReturn(true);
        $menu->shouldReceive('getDomProperty')->with('textContent')->once()->andReturn(' Gestión ');
        $menu->shouldReceive('click')->once();

        $driver = Mockery::mock(RemoteWebDriver::class);
        $driver->shouldReceive('findElements')->once()->andReturn([$menu]);
        $driver->shouldReceive('executeScript')->once()->andReturn(true);

        $method = new ReflectionMethod(ItacaFeReader::class, 'clickText');
        $method->invoke(new ItacaFeReader($driver), 'a', 'Gestión');
        $this->addToAssertionCount(1);
    }

    /** ZK pot substituir els elements abans que es llija el menú contextual. */
    public function test_reintenta_el_menu_quan_zk_substitueix_un_element(): void
    {
        $obsolete = Mockery::mock(RemoteWebElement::class);
        $obsolete->shouldReceive('getDomProperty')->once()->andThrow(
            new \Facebook\WebDriver\Exception\StaleElementReferenceException('Element substituït')
        );
        $menu = Mockery::mock(RemoteWebElement::class);
        $menu->shouldReceive('getDomProperty')->with('textContent')->once()->andReturn('Ver Detalle');
        $menu->shouldReceive('isDisplayed')->once()->andReturn(true);
        $menu->shouldReceive('click')->once();
        $driver = Mockery::mock(RemoteWebDriver::class);
        $driver->shouldReceive('findElements')->twice()->andReturn([$obsolete], [$menu]);
        $driver->shouldReceive('executeScript')->once()->andReturn(true);

        (new ReflectionMethod(ItacaFeReader::class, 'clickText'))->invoke(
            new ItacaFeReader($driver), '.z-menuitem-text', 'Ver Detalle'
        );
        $this->addToAssertionCount(1);
    }
}
