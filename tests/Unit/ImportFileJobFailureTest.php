<?php

declare(strict_types=1);

namespace Mallto\Admin\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Mallto\Admin\Data\ImportRecord;
use Mallto\Admin\Data\ImportSetting;
use Mallto\Admin\Jobs\ImportFileJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Private SQLite only; no host application bootstrap, queue or external services. */
final class ImportFileJobFailureTest extends TestCase
{
    private Manager $database;
    private mixed $previousContainer;
    private mixed $previousFacade;
    private mixed $previousResolver;
    private mixed $previousDispatcher;

    protected function setUp(): void
    {
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $container = new Container();
        $container->instance('config', new Repository());
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        Log::swap(new class {
            public function warning($message): void {}
        });
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->database->bootEloquent();
        Model::unsetEventDispatcher();
        $schema = $this->database->getConnection()->getSchemaBuilder();
        $schema->create('import_records', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('import_handler');
            $table->string('status');
            $table->text('failure_reason')->nullable();
            $table->timestamp('finish_at')->nullable();
            $table->timestamps();
        });
        $schema->create('import_settings', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('import_handler');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->database->getDatabaseManager()->disconnect();
        $this->previousResolver === null ? Model::unsetConnectionResolver() : Model::setConnectionResolver($this->previousResolver);
        $this->previousDispatcher === null ? Model::unsetEventDispatcher() : Model::setEventDispatcher($this->previousDispatcher);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public static function activeStatuses(): array
    {
        return [['not_start'], ['processing']];
    }

    #[DataProvider('activeStatuses')]
    public function test_failure_uses_current_handler_fields_and_never_retries_import(string $status): void
    {
        $handler = new class {
            public int $failures = 0;
            public function fail($record, $exception): void
            {
                $this->failures++;
                $record->update(['status' => 'failure', 'failure_reason' => $exception->getMessage()]);
            }
            public function handle($record): void { throw new \LogicException('A failure callback must not import again.'); }
        };
        app()->instance('test-import-handler', $handler);
        ImportSetting::query()->create(['import_handler' => 'test-import-handler']);
        $record = ImportRecord::query()->create(['import_handler' => 'test-import-handler', 'status' => $status]);

        (new ImportFileJob($record->id))->failed(new \RuntimeException('Invalid workbook'));

        self::assertSame(1, $handler->failures);
        self::assertSame('failure', $record->refresh()->status);
        self::assertSame('Invalid workbook', $record->failure_reason);
    }

    public function test_missing_setting_still_marks_failure_and_preserves_previous_reason(): void
    {
        $record = ImportRecord::query()->create([
            'import_handler' => 'deleted-handler', 'status' => 'not_start', 'failure_reason' => 'Earlier failure',
        ]);

        (new ImportFileJob($record->id))->failed(new \RuntimeException('Missing setting'));

        self::assertSame('failure', $record->refresh()->status);
        self::assertSame("Earlier failure\nMissing setting", $record->failure_reason);
        self::assertNotNull($record->finish_at);
    }

    public function test_late_failure_callback_preserves_completed_record(): void
    {
        $record = ImportRecord::query()->create(['import_handler' => 'test-import-handler', 'status' => 'success']);

        (new ImportFileJob($record->id))->failed(new \RuntimeException('Late failure'));

        self::assertSame('success', $record->refresh()->status);
        self::assertNull($record->failure_reason);
    }
}
