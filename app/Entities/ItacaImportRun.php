<?php

declare(strict_types=1);

namespace Intranet\Entities;

use Illuminate\Database\Eloquent\Model;

/** Coordina una lectura web del propietari per a un tutor destinatari i la revisió privada del seu esborrany. */
class ItacaImportRun extends Model
{
    /** Taula de processos web. */
    protected $table = 'itaca_import_runs';
    /** Clau UUID no autoincremental. */
    public $incrementing = false;
    /** Tipus de clau. */
    protected $keyType = 'string';
    /** Camps modificats exclusivament pel servei d'importació. */
    protected $guarded = [];
    /** Dades estructurades del procés, sense sessions ni credencials. */
    protected $casts = ['question' => 'array', 'response' => 'array', 'review' => 'array', 'deadline' => 'datetime'];
    /** No publica decisions internes ni tokens del bloqueig. */
    protected $hidden = ['review', 'lock_owner', 'response', 'teacher_id', 'target_teacher_id'];
}
