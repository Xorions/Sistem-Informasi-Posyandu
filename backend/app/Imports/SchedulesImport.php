<?php

namespace App\Imports;

use App\Http\Requests\StoreScheduleRequest;
use App\Models\Schedule;

class SchedulesImport extends BaseEntityImport
{
    public function entityName(): string
    {
        return 'schedules';
    }

    public static function expectedTemplateColumns(): array
    {
        return ['title', 'date', 'start_time', 'end_time', 'location', 'description', 'status'];
    }

    protected function prepareRow(array $row): array
    {
        $status = $this->cleanString($row['status'] ?? null);

        return [
            'posyandu_id' => $this->posyandu->id,
            'title' => $this->cleanString($row['title'] ?? null),
            'date' => $this->normalizeDate($row['date'] ?? null),
            'start_time' => $this->normalizeTime($row['start_time'] ?? null),
            'end_time' => $this->normalizeTime($row['end_time'] ?? null),
            'location' => $this->cleanString($row['location'] ?? null),
            'description' => $this->cleanString($row['description'] ?? null),
            'status' => $status !== null ? strtolower($status) : 'scheduled',
        ];
    }

    protected function rules(array $data): array
    {
        return (new StoreScheduleRequest())->rules();
    }

    protected function persistRow(array $data): string
    {
        // Kunci idempotensi: (posyandu_id, title, date)
        $existing = Schedule::where('posyandu_id', $this->posyandu->id)
            ->where('title', $data['title'])
            ->whereDate('date', $data['date'])
            ->first();

        if ($existing && ! $this->updateExisting) {
            return 'skipped';
        }

        $payload = [
            'posyandu_id' => $this->posyandu->id,
            'title' => $data['title'],
            'date' => $data['date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'location' => $data['location'] ?? $this->posyandu->alamat,
            'description' => $data['description'],
            'status' => $data['status'] ?: 'scheduled',
        ];

        if ($existing) {
            $existing->update($payload);

            return 'updated';
        }

        Schedule::create($payload);

        return 'inserted';
    }

    private function normalizeTime(mixed $value): ?string
    {
        $cleaned = $this->cleanString($value);
        if ($cleaned === null) {
            return null;
        }

        // Terima HH:MM:SS lalu potong ke HH:MM sesuai rule StoreScheduleRequest
        if (preg_match('/^(\d{2}:\d{2}):\d{2}$/', $cleaned, $m) === 1) {
            return $m[1];
        }

        return $cleaned;
    }
}
