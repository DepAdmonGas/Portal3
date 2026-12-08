<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Sasisopa\CursoCalendario;
use App\Core\TwoFactorAuth;
use App\Models\Sasisopa\InvestigacionIncidenteAccidenteNo;

class Usuario extends Model
{
    protected $table = 'tb_usuarios';

    protected $primaryKey = 'id';

    public $incrementing = true;

    protected $keyType = 'int';

    public $timestamps = false;

    protected $fillable = [
        'nombre',
        'email',
        'telefono',
        'foto',
        'id_gas',
        'id_puesto',
        'usuario',
        'fecha_nacimiento',
        'estado_civil',
        'seguro_social',
        'domicilio',
        'firma',
        'bitacora_app',
        'fecha_ingreso',
        'responsabilidad_sgm',
        'estatus'
    ];

    // Campos que nunca se exponen en serialización JSON
    protected $hidden = [
        'password',
        'password_hash',
        'auth_version',
        'recovery_email_binding',
        'two_factor_secret',
        'two_factor_backup_codes',
        'two_factor_last_step',
        'bitacora_app',
    ];

    // Campos que NO pueden ser asignados masivamente
    protected $guarded = [
        'id',
        'id_gas',
        'estatus',
        'two_factor_enabled',
        'created_at',
        'updated_at',
        'firma',
    ];


    protected static function boot()
    {
        parent::boot();

        // Al crear: establecer valores por defecto seguros
        static::creating(function ($model) {
            if (empty($model->estatus)) {
                $model->estatus = 0; // Activo por defecto
            }
            if (empty($model->id_gas)) {
                $model->id_gas = 1; // Estación por defecto
            }
        });

        // Al actualizar: prevenir cambios a campos sensibles
        static::updating(function ($model) {
            // Verificar cambios en campos críticos
            if ($model->isDirty(['estatus', 'id_gas', 'two_factor_enabled'])) {
                throw new \Exception('No puede modificar campos sensibles (estatus, id_gas, two_factor_enabled) directamente. Use métodos específicos.');
            }
        });
    }

    protected function getDirtyForUpdate(): array
    {
        $changes = parent::getDirtyForUpdate();
        if (array_key_exists('email', $changes) && array_key_exists('recovery_email_binding', $this->getAttributes())) {
            // Limpiar el vínculo en la misma escritura, incluso si se verificó después de cargar el modelo.
            $this->recovery_email_binding = null;
            $changes['recovery_email_binding'] = null;
        }

        return $changes;
    }

    protected $casts = [
        'two_factor_enabled' => 'boolean',
        'two_factor_backup_codes' => 'array'
    ];

    public function puesto()
    {
        return $this->belongsTo(Puestos::class, 'id_puesto');
    }

    public function estacion()
    {
        return $this->belongsTo(Estacion::class, 'id_gas');
    }

    public function scopeActivo($query)
    {
        return $query->where('estatus', 0);
    }

    public function menus()
    {
        return $this->belongsToMany(Menu::class, 'usuarios_menus', 'usuario_id', 'menu_id')
            ->withPivot('tipo');
    }

    public static function buscarFirma(string $usuario)
    {
        return self::where('nombre', 'LIKE', $usuario)
            ->where('estatus', 0)
            ->orderByDesc('id')
            ->value('firma');
    }

    public function familiares()
    {
        return $this->hasMany(UsuariosFamiliares::class, 'id_usuario');
    }

    public function formaciones()
    {
        return $this->hasMany(UsuariosFormacionAcademica::class, 'id_usuario');
    }

    public function experiencias()
    {
        return $this->hasMany(UsuariosExperienciaLaboral::class, 'id_usuario');
    }

    public function experienciaEmpresa()
    {
        return $this->hasMany(UsuariosExperienciaEmpresaGrupo::class, 'id_usuario');
    }

    public function ultimaExperiencia()
    {
        return $this->hasOne(UsuariosExperienciaEmpresaGrupo::class, 'id_usuario')
            ->latest('periodo_inicio');
    }

    public function getPorcentajeCumplimientoAttribute()
    {
        $total = 0;
        $totalCampos = 9;

        // campos base
        if (!empty($this->email)) $total++;
        if (!empty($this->telefono)) $total++;
        if (!empty($this->fecha_nacimiento) && $this->fecha_nacimiento !== '0000-00-00') $total++;
        if (!empty($this->estado_civil)) $total++;
        if (!empty($this->seguro_social)) $total++;
        if (!empty($this->domicilio)) $total++;

        // relaciones
        if ($this->familiares()->exists()) $total++;
        if ($this->formaciones()->exists()) $total++;
        if ($this->experiencias()->exists()) $total++;

        return round(($total / $totalCampos) * 100, 2);
    }

    public function capacitaciones()
    {
        return $this->hasMany(CursoCalendario::class, 'id_personal');
    }

    public function firmasBitacora()
    {
        return $this->hasMany(
            UsuariosFirmaBitacora::class,
            'id_usuario'
        );
    }

    public function investigaciones()
    {
        return $this->hasMany(
            InvestigacionIncidenteAccidenteNo::class,
            'id_usuario'
        );
    }

    /**
     * Verifica si el usuario tiene 2FA habilitado
     * 
     * @return bool True si 2FA está habilitado
     */
    public function hasTwoFactorEnabled(): bool
    {
        return (bool) ($this->two_factor_enabled ?? false);
    }

    public function hasAuthenticator(): bool
    {
        return $this->hasTwoFactorEnabled() && !empty($this->two_factor_secret);
    }

    /**
     * Verifica el código TOTP
     * 
     * @param string $code Código TOTP a verificar
     * @return bool True si el código es válido
     */
    public function verifyTwoFactorCode(string $code): bool
    {
        if (!$this->two_factor_enabled || !$this->two_factor_secret) {
            return false;
        }

        return TwoFactorAuth::verifyCode($this->two_factor_secret, $code);
    }

    /**
     * Verifica un código de respaldo
     * 
     * @param string $code Código de respaldo
     * @return bool True si el código es válido y no usado
     */
    public function verifyBackupCode(string $code): bool
    {
        if (!$this->two_factor_backup_codes) {
            return false;
        }

        $index = TwoFactorAuth::verifyBackupCode($code, $this->two_factor_backup_codes);

        if ($index !== null) {
            // Marcar código como usado
            $codes = $this->two_factor_backup_codes;
            $codes[$index]['used'] = true;
            $this->two_factor_backup_codes = $codes;
            $this->save();

            return true;
        }

        return false;
    }

    /**
     * Habilita 2FA para el usuario
     * 
     * @param string $secret Secreto TOTP
     * @return self
     */
    public function enableTwoFactor(string $secret): self
    {
        return $this->setTwoFactorConfiguration(TwoFactorAuth::seal($secret), TwoFactorAuth::generateBackupCodes());
    }

    /**
     * Deshabilita 2FA para el usuario
     * 
     * @return self
     */
    public function disableTwoFactor(): self
    {
        return $this->setTwoFactorConfiguration(null);
    }

    public function setTwoFactorConfiguration(
        #[\SensitiveParameter] ?string $sealedSecret,
        #[\SensitiveParameter] array $backupCodes = [],
        ?int $usedStep = null,
        bool $keepVerification = false
    ): self {
        $storedCodes = array_map(static fn (array $entry) => [
            'hash' => $entry['hash'],
            'used' => (bool) ($entry['used'] ?? false),
        ], $backupCodes);

        // Las rutas de configuración autorizadas escriben los campos protegidos juntas.
        self::query()->whereKey($this->getKey())->update([
            'two_factor_secret' => $sealedSecret,
            'two_factor_enabled' => $sealedSecret !== null || $keepVerification,
            'two_factor_backup_codes' => $sealedSecret !== null || $keepVerification ? json_encode($storedCodes, JSON_THROW_ON_ERROR) : null,
            'two_factor_last_step' => $usedStep,
            'auth_version' => $this->getConnection()->raw('auth_version + 1'),
        ]);

        return $this->refresh();
    }

    public function revokeAuthenticator(#[\SensitiveParameter] array $backupCodes): self
    {
        return $this->setTwoFactorConfiguration(null, $backupCodes, keepVerification: true);
    }

    /**
     * Genera la URL para el código QR de configuración
     * 
     * @param string $issuer Nombre de la aplicación
     * @return string URL otpauth://
     */
    public function getTwoFactorQrCodeUrl(string $issuer = 'Portal3'): string
    {
        if (!$this->two_factor_secret) {
            return '';
        }

        return TwoFactorAuth::getQrCodeUrl(
            $this->two_factor_secret,
            $issuer,
            $this->email ?? $this->usuario
        );
    }
}
