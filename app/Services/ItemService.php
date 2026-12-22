<?php

namespace App\Services;

use App\Enums\ContactMethod;
use App\Enums\ItemResolution;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Models\Item;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ItemService
{
    private const MUTABLE_FIELDS = [
        'type', 'category_id', 'district_id', 'metro_station_id', 'title',
        'description', 'brand', 'color', 'distinctive_features', 'location_text',
        'event_date', 'event_time_from', 'event_time_to', 'latitude', 'longitude', 'contact_method',
    ];

    private const PROTECTED_FIELDS = [
        'id', 'user_id', 'role', 'is_admin', 'published_at', 'closed_at',
        'deleted_at', 'created_at', 'updated_at', 'resolution',
    ];

    public function __construct(
        private readonly PhotoService $photos,
        private readonly MatchService $matches,
    ) {}

    /** @param list<UploadedFile> $photos */
    public function create(User $user, array $data, array $photos = []): Item
    {
        $this->assertProtectedFields($data);
        $status = $this->editableStatus($data['status'] ?? ItemStatus::Published);
        $connection = $user->getConnection();
        $staged = $this->stagePhotos($photos, $connection->getName());

        return $this->withStagedPhotos($connection, $staged, function () use ($user, $data, $status, $staged, $connection): Item {
            // Profile updates use the same user mutex. Ownership is never client data.
            $owner = User::on($connection->getName())->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $attributes = $this->validatedAttributes($owner, $data);
            $this->assertPhotoCount($status, count($staged));

            $item = new Item;
            $item->setConnection($connection->getName());
            $item->fill($attributes);
            $item->user_id = $owner->getKey();
            $item->status = $status;
            $item->published_at = $status === ItemStatus::Published ? now('UTC') : null;
            $item->save();

            $this->attachPhotos($item, $staged, 0);
            $this->resequencePhotos($item);
            $this->matches->refreshAffected($item);

            return $this->loaded($item);
        });
    }

    /**
     * An Item row is the mutex for the final count/ownership of all its photos.
     * Files are staged once, outside the transaction (including any retryable
     * callback). Only database writes and matcher work happen inside it.
     *
     * @param list<UploadedFile> $photos
     * @param list<int> $removePhotoIds
     */
    public function update(Item $item, array $data, array $photos = [], array $removePhotoIds = []): Item
    {
        $this->assertProtectedFields($data);
        $removePhotoIds = $this->removalIds($removePhotoIds);
        $requestedStatus = array_key_exists('status', $data) ? $this->editableStatus($data['status']) : null;
        $connection = $item->getConnection();
        $staged = $this->stagePhotos($photos, $connection->getName());

        return $this->withStagedPhotos($connection, $staged, function () use ($item, $data, $requestedStatus, $staged, $removePhotoIds, $connection): Item {
            $locked = Item::on($connection->getName())->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($locked);
            $owner = User::on($connection->getName())->whereKey($locked->user_id)->lockForUpdate()->firstOrFail();
            $attributes = $this->validatedAttributes($owner, $data, $locked);
            $status = $requestedStatus ?? $locked->status;
            $existing = $locked->photos()->lockForUpdate()->get();

            if (count(array_intersect($existing->modelKeys(), $removePhotoIds)) !== count($removePhotoIds)) {
                throw ValidationException::withMessages([
                    'remove_photo_ids' => 'Можно удалить только фотографии этого объявления.',
                ]);
            }

            $this->assertPhotoCount($status, $existing->count() - count($removePhotoIds) + count($staged));
            $oldPaths = $existing->whereIn('id', $removePhotoIds)
                ->where('disk', PhotoService::DISK)->pluck('path')->all();

            // Database deletion is atomic; old files stay intact until confirmed commit.
            if ($removePhotoIds !== []) {
                $locked->photos()->whereKey($removePhotoIds)->delete();
            }

            $nextOrder = $existing->isEmpty() ? 0 : ((int) $existing->max('sort_order')) + 1;
            $this->attachPhotos($locked, $staged, $nextOrder);
            $this->resequencePhotos($locked);
            $oldStatus = $locked->status;
            $locked->fill($attributes);
            $locked->status = $status;

            if ($status === ItemStatus::Draft) {
                $locked->published_at = null;
            } elseif ($oldStatus !== ItemStatus::Published || $locked->published_at === null) {
                $locked->published_at = now('UTC');
            }

            $locked->save();
            $this->matches->refreshAffected($locked);

            if ($oldPaths !== []) {
                $connection->afterCommit(fn () => $this->safelyCleanup($oldPaths, $connection->getName()));
            }

            return $this->loaded($locked);
        });
    }

    public function close(Item $item, array $data): Item
    {
        $this->assertProtectedFields(Arr::except($data, ['resolution']));
        $resolution = $data['resolution'] ?? null;
        $resolution = $resolution instanceof ItemResolution ? $resolution->value : $resolution;
        Validator::make(['resolution' => $resolution], [
            'resolution' => ['required', Rule::enum(ItemResolution::class)],
            'status' => ['prohibited'],
        ], [
            'resolution.required' => 'Укажите результат поиска.',
            'resolution.enum' => 'Выберите допустимый результат поиска.',
        ])->validate();

        if (array_key_exists('status', $data)) {
            throw ValidationException::withMessages(['status' => 'Статус изменяется только сервером.']);
        }

        $connection = $item->getConnection();

        return $connection->transaction(function () use ($item, $resolution, $connection): Item {
            $locked = Item::on($connection->getName())->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            $this->assertEditable($locked);
            $locked->status = ItemStatus::Closed;
            $locked->resolution = ItemResolution::from($resolution);
            $locked->closed_at = now('UTC');
            $locked->save();
            $this->matches->refreshAffected($locked);

            return $this->loaded($locked);
        });
    }

    public function delete(Item $item): void
    {
        $connection = $item->getConnection();

        $connection->transaction(function () use ($item, $connection): void {
            $locked = Item::on($connection->getName())->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            $locked->delete();
            $this->matches->refreshAffected($locked);
            // Soft delete retains photos and history. The dedicated retention CLI
            // owns physical cleanup; active matcher pairs are invalidated by matcher.
        });
    }

    /** @param list<UploadedFile> $uploads */
    private function stagePhotos(array $uploads, string $connectionName): array
    {
        if (count($uploads) > PhotoService::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Можно загрузить не более 5 фотографий.']);
        }

        $staged = [];

        try {
            foreach ($uploads as $upload) {
                if (! $upload instanceof UploadedFile) {
                    throw ValidationException::withMessages(['photos' => 'Фотографии должны быть загруженными файлами.']);
                }

                $staged[] = $this->photos->store($upload);
            }
        } catch (Throwable $exception) {
            $this->safelyCleanup(array_column($staged, 'path'), $connectionName);

            throw $exception;
        }

        return $staged;
    }

    private function withStagedPhotos(Connection $connection, array $staged, Closure $command): Item
    {
        $newPaths = array_column($staged, 'path');

        try {
            if ($newPaths !== [] && $connection->transactionLevel() > 0) {
                // A caller may later roll back an outer transaction after our nested
                // savepoint committed. Register on each still-pending ancestor, not
                // only on the child: Laravel discards committed-child rollback hooks.
                foreach (app('db.transactions')->getPendingTransactions() as $transaction) {
                    if ($transaction->connection === $connection->getName()) {
                        $transaction->addCallbackForRollback(fn () => $this->safelyCleanup($newPaths, $connection->getName()));
                    }
                }
            }

            return $connection->transaction($command);
        } catch (Throwable $exception) {
            // Never infer rollback from an exception, especially afterCommit errors.
            // A PRIMARY reference check conservatively preserves committed new files.
            $this->safelyCleanup($newPaths, $connection->getName());

            throw $exception;
        }
    }

    private function attachPhotos(Item $item, array $staged, int $startOrder): void
    {
        foreach ($staged as $offset => $metadata) {
            $item->photos()->create($metadata + ['sort_order' => $startOrder + $offset]);
        }
    }

    private function resequencePhotos(Item $item): void
    {
        foreach ($item->photos()->get() as $order => $photo) {
            $photo->sort_order = $order;
            $photo->is_cover = $order === 0;

            if ($photo->isDirty()) {
                $photo->save();
            }
        }
    }

    private function loaded(Item $item): Item
    {
        return Item::on($item->getConnectionName())->with(CatalogService::RELATIONS)->findOrFail($item->getKey());
    }

    private function assertProtectedFields(array $data): void
    {
        $errors = [];

        foreach (self::PROTECTED_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $errors[$field] = 'Это поле изменяется только сервером.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function editableStatus(mixed $status): ItemStatus
    {
        $status = $status instanceof ItemStatus ? $status : (is_string($status) ? ItemStatus::tryFrom($status) : null);

        if (! in_array($status, [ItemStatus::Draft, ItemStatus::Published], true)) {
            throw ValidationException::withMessages(['status' => 'Можно выбрать только черновик или опубликованное объявление.']);
        }

        return $status;
    }

    private function assertEditable(Item $item): void
    {
        if (! in_array($item->status, [ItemStatus::Draft, ItemStatus::Published], true)) {
            throw ValidationException::withMessages([
                'status' => 'Закрытое или скрытое объявление нельзя изменять или публиковать этим действием.',
            ]);
        }
    }

    private function assertPhotoCount(ItemStatus $status, int $count): void
    {
        if ($count > PhotoService::MAX_PHOTOS || ($status === ItemStatus::Published && $count < 1)) {
            throw ValidationException::withMessages([
                'photos' => 'Опубликованное объявление должно содержать от 1 до 5 фотографий; черновик — не более 5.',
            ]);
        }
    }

    private function removalIds(array $ids): array
    {
        $normalized = [];

        foreach ($ids as $id) {
            $value = (is_int($id) || is_string($id))
                ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

            if ($value === false) {
                throw ValidationException::withMessages(['remove_photo_ids' => 'Укажите корректные идентификаторы фотографий.']);
            }

            $normalized[] = $value;
        }

        if (count($normalized) !== count(array_unique($normalized))) {
            throw ValidationException::withMessages(['remove_photo_ids' => 'Идентификаторы удаляемых фотографий не должны повторяться.']);
        }

        return $normalized;
    }

    private function validatedAttributes(User $owner, array $data, ?Item $item = null): array
    {
        $effective = $item ? Arr::only($item->getAttributes(), self::MUTABLE_FIELDS) : [];

        if ($item && $item->event_date) {
            $effective['event_date'] = $item->event_date->format('Y-m-d');
        }

        foreach (Arr::only($data, self::MUTABLE_FIELDS) as $key => $value) {
            $effective[$key] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface && $key === 'event_date' => $value->format('Y-m-d'),
                default => $value,
            };
        }

        $validator = Validator::make($effective, [
            'type' => ['required', Rule::enum(ItemType::class)],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')->where('is_active', true)],
            'metro_station_id' => ['nullable', 'integer', Rule::exists('metro_stations', 'id')->where('is_active', true)],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:5000'],
            'brand' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:100'],
            'distinctive_features' => ['nullable', 'string', 'max:1000'],
            'location_text' => ['required', 'string', 'max:255'],
            'event_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now('Europe/Minsk')->format('Y-m-d')],
            'event_time_from' => ['nullable', 'date_format:H:i,H:i:s'],
            'event_time_to' => ['nullable', 'date_format:H:i,H:i:s'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact_method' => ['required', Rule::enum(ContactMethod::class)],
        ], [
            'required' => 'Заполните обязательное поле :attribute.',
            'string' => 'Поле :attribute должно быть строкой.',
            'integer' => 'Поле :attribute должно быть целым числом.',
            'numeric' => 'Поле :attribute должно быть числом.',
            'max' => 'Поле :attribute превышает допустимую длину.',
            'between' => 'Поле :attribute находится вне допустимого диапазона.',
            'exists' => 'Выберите действующее значение справочника.',
            'enum' => 'Выберите допустимое значение поля :attribute.',
            'date_format' => 'Укажите корректную дату или время.',
            'event_date.before_or_equal' => 'Дата события не может быть в будущем по времени Минска.',
        ]);

        $validator->after(function ($validator) use ($effective, $owner): void {
            if (empty($effective['district_id']) && empty($effective['metro_station_id'])) {
                $validator->errors()->add('district_id', 'Укажите район или станцию метро.');
            }

            $from = $effective['event_time_from'] ?? null;
            $to = $effective['event_time_to'] ?? null;

            if ($from && $to && ! $validator->errors()->has('event_time_from') && ! $validator->errors()->has('event_time_to')) {
                $from = strlen($from) === 5 ? $from.':00' : $from;
                $to = strlen($to) === 5 ? $to.':00' : $to;

                if ($to < $from) {
                    $validator->errors()->add('event_time_to', 'Конец интервала не может быть раньше начала.');
                }
            }

            $method = ContactMethod::tryFrom(is_string($effective['contact_method'] ?? null) ? $effective['contact_method'] : '');
            $value = match ($method) {
                ContactMethod::Email => $owner->email,
                ContactMethod::Phone => $owner->phone,
                ContactMethod::Telegram => $owner->telegram,
                default => null,
            };

            if ($method && (! is_string($value) || trim($value) === '')) {
                $validator->errors()->add('contact_method', 'Сначала заполните выбранный контакт в своём профиле.');
            }
        });

        return $validator->validate();
    }

    private function safelyCleanup(array $paths, string $connectionName): void
    {
        try {
            $this->photos->cleanupUnreferenced($paths, $connectionName);
        } catch (Throwable) {
            // An adapter, logger or decorated PhotoService must not turn a
            // successful commit into an apparent failed mutation.
            try {
                Log::warning('Очистку файлов фотографий необходимо повторить.');
            } catch (Throwable) {
            }
        }
    }
}
