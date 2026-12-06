<table class="data">
    <thead>
        <tr>
            @foreach ($columns as $column)
                <th class="{{ ($column['align'] ?? '') === 'right' ? 'r' : '' }}">{{ $column['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>
                @foreach ($columns as $column)
                    <td class="{{ ($column['align'] ?? '') === 'right' ? 'r' : '' }}">{{ $row[$column['key']] ?? '' }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) }}">No records for these filters.</td></tr>
        @endforelse
        @if ($totals)
            <tr class="total">
                @foreach ($columns as $column)
                    <td class="{{ ($column['align'] ?? '') === 'right' ? 'r' : '' }}">{{ $totals[$column['key']] ?? '' }}</td>
                @endforeach
            </tr>
        @endif
    </tbody>
</table>
