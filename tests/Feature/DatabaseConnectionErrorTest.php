<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

class DatabaseConnectionErrorTest extends TestCase
{
    public function test_api_database_connection_failures_return_a_safe_service_unavailable_response(): void
    {
        $pdoException = new PDOException('Database details must not be exposed.', 7);
        $pdoException->errorInfo = ['08006', 7, 'Connection failure'];

        Route::get('/api/testing/database-connection-error', function () use ($pdoException) {
            throw new QueryException('pgsql', 'select * from users', [], $pdoException);
        });

        $this->getJson('/api/testing/database-connection-error')
            ->assertServiceUnavailable()
            ->assertExactJson([
                'success' => false,
                'code' => 'database_unavailable',
                'message' => 'The server cannot connect to its database. Please try again shortly.',
            ]);
    }

    public function test_non_connection_database_errors_keep_the_default_error_response(): void
    {
        $pdoException = new PDOException('Unique constraint violation.', '23505');
        $pdoException->errorInfo = ['23505', 7, 'Unique constraint violation'];

        Route::get('/api/testing/database-query-error', function () use ($pdoException) {
            throw new QueryException('pgsql', 'insert into users', [], $pdoException);
        });

        $this->getJson('/api/testing/database-query-error')
            ->assertInternalServerError()
            ->assertJsonMissingPath('code');
    }
}
