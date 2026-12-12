<tr class="tfoot-row font-mono">
    <td colspan="4" class="text-right font-bold" style="font-family: inherit;">{{ $totalsLabel }}</td>
    <td class="text-right font-bold">{{ sprintf('%02d:%02d', intdiv($t['scheduled_minutes'], 60), $t['scheduled_minutes'] % 60) }}</td>
    <td class="text-right font-bold">{{ sprintf('%02d:%02d', intdiv($t['worked_minutes'], 60), $t['worked_minutes'] % 60) }}</td>
    <td class="text-right font-bold">
        @if ($t['balance_minutes'] > 0)
            <span class="text-positive">+{{ sprintf('%02d:%02d', intdiv($t['balance_minutes'], 60), $t['balance_minutes'] % 60) }}</span>
        @elseif ($t['balance_minutes'] < 0)
            <span class="text-negative">-{{ sprintf('%02d:%02d', intdiv(abs($t['balance_minutes']), 60), abs($t['balance_minutes']) % 60) }}</span>
        @else
            00:00
        @endif
    </td>
    <td class="text-right font-bold">{{ sprintf('%02d:%02d', intdiv($t['absence_minutes'], 60), $t['absence_minutes'] % 60) }}</td>
    <td class="text-right font-bold">{{ sprintf('%02d:%02d', intdiv($t['delay_minutes'], 60), $t['delay_minutes'] % 60) }}</td>
    <td class="text-right font-bold">{{ sprintf('%02d:%02d', intdiv($t['night_minutes'], 60), $t['night_minutes'] % 60) }}</td>
    <td class="text-center font-bold">{{ $t['shifts_count'] }}</td>
    <td colspan="2" class="text-center" style="font-family: inherit; font-size: 6.5pt;">
        {{ $t['reviewed_count'] }} Conferidos • {{ $t['with_reservation_count'] }} com Ressalva
    </td>
</tr>
