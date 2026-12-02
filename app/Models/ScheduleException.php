<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Pelajaran yang ditiadakan pada tanggal tertentu (libur atau jam kosong).
 * Lihat migrasi create_schedule_exceptions_table.
 */
class ScheduleException extends Model
{
    public const TYPES = ['libur', 'jam_kosong'];

    protected $fillable = ['type', 'start_date', 'end_date', 'class_id', 'schedule_id', 'note'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function schedule()
    {
        return $this->belongsTo(Schedule::class, 'schedule_id');
    }

    /** Pengecualian yang mencakup tanggal ini (YYYY-MM-DD). */
    public function scopeCovering(Builder $query, string $date): Builder
    {
        return $query->where('start_date', '<=', $date)->where('end_date', '>=', $date);
    }

    /** Apakah pengecualian ini berlaku untuk jadwal tersebut (tanggal sudah dicek di query). */
    public function appliesTo(Schedule $schedule): bool
    {
        if ($this->schedule_id) {
            return (int) $this->schedule_id === (int) $schedule->id;
        }

        return ! $this->class_id || (int) $this->class_id === (int) $schedule->class_id;
    }

    /** Pengecualian untuk jadwal ini pada tanggal itu, atau null bila pelajaran tetap berjalan. */
    public static function for(Schedule $schedule, CarbonInterface|string $date): ?self
    {
        return self::lookup(self::day($date))($schedule);
    }

    /**
     * Pencari pengecualian untuk banyak jadwal pada satu tanggal dengan satu query.
     *
     * @return \Closure(Schedule): ?self
     */
    public static function lookup(CarbonInterface|string $date): \Closure
    {
        $exceptions = self::covering(self::day($date))->get();

        return fn (Schedule $schedule) => self::pick($exceptions, $schedule);
    }

    /** Jam kosong lebih spesifik daripada libur, jadi didahulukan. */
    private static function pick(Collection $exceptions, Schedule $schedule): ?self
    {
        return $exceptions
            ->filter(fn (self $e) => $e->appliesTo($schedule))
            ->sortByDesc(fn (self $e) => $e->schedule_id ? 2 : ($e->class_id ? 1 : 0))
            ->first();
    }

    /** Bentuk di respons API: `{ "type": "libur", "note": "Libur semester" }`. */
    public function toApi(): array
    {
        return ['type' => $this->type, 'note' => $this->note];
    }

    /** "Libur: Libur semester" / "Jam kosong: Rapat guru". */
    public function label(): string
    {
        return ($this->type === 'libur' ? 'Libur' : 'Jam kosong').": {$this->note}";
    }

    private static function day(CarbonInterface|string $date): string
    {
        return is_string($date) ? Carbon::parse($date)->toDateString() : $date->toDateString();
    }
}
