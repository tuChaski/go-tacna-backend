<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ConductorPerfil extends Model
{
    use HasFactory;

    protected $table = 'conductor_perfiles';

    protected $fillable = [
        'usuario_id',
        'empresa_id',
        'licencia_conducir',
        'estado_operativo',
        'whatsapp_numero',
        'whatsapp_autorizado',
    ];

    protected $hidden = ['whatsapp_numero', 'whatsapp_autorizado'];

    protected $casts = ['whatsapp_autorizado' => 'boolean'];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function microActual(): HasOne
    {
        return $this->hasOne(Micro::class, 'conductor_actual_id');
    }

    public function microsOperados(): HasMany
    {
        return $this->hasMany(Micro::class, 'conductor_actual_id');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(ConductorMicro::class, 'conductor_perfil_id');
    }
}
