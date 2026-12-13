<?php

namespace App\Domain\LaborRules;

use App\Models\Employee;
use App\Models\LaborRuleProfile;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

final class OccurrenceRules
{
    public const TYPES = [
        'vacation' => 'Férias',
        'certificate' => 'Atestado integral',
        'partial_certificate' => 'Atestado parcial',
        'certificate_period' => 'Atestado de vários dias',
        'schedule_rest' => 'Folga de escala',
        'compensatory_rest' => 'Folga compensatória',
    ];

    public const SUBTYPES = [
        'legal_leave' => 'Licença legal',
        'maternity_leave' => 'Licença-maternidade',
        'paternity_leave' => 'Licença-paternidade',
        'unpaid_leave' => 'Licença sem vencimentos',
        'health_leave' => 'Afastamento por saúde',
        'assignment' => 'Afastamento por cessão',
        'administrative_leave' => 'Afastamento administrativo',
    ];

    public const EFFECTS = [
        'suspend' => 'Suspender previsão',
        'justify' => 'Justificar ausência',
        'preserve' => 'Manter obrigação',
        'cycle' => 'Consultar ciclo',
        'offset' => 'Simular gozo',
    ];

    public static function fixedEffect(string $type): ?string
    {
        return match ($type) {
            'vacation' => 'suspend',
            'certificate', 'partial_certificate', 'certificate_period' => 'justify',
            'schedule_rest' => 'cycle',
            'compensatory_rest' => 'offset',
            default => null,
        };
    }

    public static function accepts(string $type, mixed $effect): bool
    {
        if (isset(self::SUBTYPES[$type])) {
            return in_array($effect, ['suspend', 'justify', 'preserve'], true);
        }

        return isset(self::TYPES[$type]) && $effect === self::fixedEffect($type);
    }

    public static function validate(mixed $rules): void
    {
        if (! is_array($rules)) {
            throw ValidationException::withMessages(['occurrenceRules' => 'Configuração de ocorrências inválida.']);
        }

        foreach ($rules as $type => $effect) {
            if (! is_string($type) || ! self::accepts($type, $effect)) {
                throw ValidationException::withMessages(['occurrenceRules' => 'Selecione um efeito permitido para cada ocorrência.']);
            }
        }
    }

    /** Somente uma atribuição explícita e vigente pode fundamentar a simulação. */
    public static function assignedProfile(Employee $employee, CarbonInterface $date): ?LaborRuleProfile
    {
        $day = $date->toDateString();
        $assignments = $employee->laborRuleProfileAssignments->filter(
            fn ($assignment) => $assignment->effective_from->toDateString() <= $day
                && (! $assignment->effective_until || $assignment->effective_until->toDateString() >= $day)
        );

        if ($assignments->count() !== 1) {
            return null;
        }

        $profile = $assignments->first()->laborRuleProfile;

        return $profile && filled($profile->legal_reference) && $employee->isProfileCompatible($profile, $date)
            ? $profile : null;
    }
}
