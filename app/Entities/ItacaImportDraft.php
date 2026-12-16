<?php

declare(strict_types=1);

namespace Intranet\Entities;

use Illuminate\Database\Eloquent\Model;

/** Lectura ITACA amb iniciador conservat i confirmació reservada al tutor destinatari. */
class ItacaImportDraft extends Model
{
    /** Taula exclusiva d'esborranys d'importació. */
    protected $table = 'itaca_import_drafts';

    /** L'identificador públic és un UUID, no un autoincrement. */
    public $incrementing = false;

    /** Tipus de la clau UUID. */
    protected $keyType = 'string';

    /** Camps controlats pel servei d'esborranys. */
    protected $fillable = ['id', 'teacher_id', 'target_teacher_id', 'payload', 'states', 'tutor_notified_at'];

    /** JSON de dades permeses i estats per clau idempotent. */
    protected $casts = ['payload' => 'array', 'states' => 'array', 'tutor_notified_at' => 'datetime'];

    /** Evita exposar la lectura en serialitzacions de model. */
    protected $hidden = ['payload', 'teacher_id', 'target_teacher_id'];
}
