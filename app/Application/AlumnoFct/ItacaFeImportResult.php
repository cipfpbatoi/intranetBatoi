<?php

declare(strict_types=1);

namespace Intranet\Application\AlumnoFct;

/** Resultat llegible de la importació d'una FE d'ITACA. */
final class ItacaFeImportResult
{
    /** @var list<string> */
    private array $avisos = [];

    public int $creades = 0;
    /** Estades amb relacions resoltes, encara sense persistir. */
    public int $importables = 0;
    public int $existents = 0;
    public int $pendents = 0;

    /** Estades omeses explícitament pel professor. */
    public int $omeses = 0;

    /** Estades que no s'han processat després d'una aturada o un error. */
    public int $noProcessades = 0;

    /** Estades amb resultat de persistència que no s'ha pogut verificar. */
    public int $desconegudes = 0;

    /** Error tècnic en memòria; mai es registra el missatge cru. */
    public ?\Throwable $error = null;

    /** Pas tècnic sense dades personals. */
    public string $errorStage = '';

    /** Indica una aturada manual que conserva les transaccions anteriors. */
    public bool $aturada = false;

    /** @var array<string, array<string, bool>> Identitats úniques dins del resultat. */
    public array $altes = [];

    /** @var array<string, array<string, bool>> Fitxes locals que es reutilitzaran. */
    public array $reutilitzacions = [];

    /** @var array<string, bool> Centres locals als quals es vincularà un codi ITACA. */
    public array $codisCentres = [];

    /** @var array<string, array<string, mixed>> Pla per clau d'estada, només en memòria. */
    public array $detalls = [];

    /** Compta una estada omesa i conserva el motiu per al resum. */
    public function addPending(string $aviso): void
    {
        $this->pendents++;
        $this->avisos[] = $aviso;
    }

    /** @return list<string> */
    public function avisos(): array
    {
        return $this->avisos;
    }
}
