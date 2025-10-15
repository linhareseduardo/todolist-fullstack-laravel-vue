<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Category;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

class NewSuggestedFeaturesTest extends TestCase
{
    use RefreshDatabase;

    // --- Testes de Autenticação ---

    public function test_token_is_invalidated_after_logout(): void
    {
        $auth = $this->authenticatedUser();
        $token = $auth['token'];

        // Faz logout
        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
             ->postJson('/api/auth/logout');

        // Tenta acessar uma rota protegida com o token antigo
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
                         ->getJson('/api/auth/me');

        $response->assertStatus(401);
    }

    public function test_old_token_is_invalidated_after_refresh(): void
    {
        $auth = $this->authenticatedUser();
        $oldToken = $auth['token'];

        // Atualiza o token
        $refreshResponse = $this->withHeaders(['Authorization' => 'Bearer ' . $oldToken])
                               ->postJson('/api/auth/refresh');

        $refreshResponse->assertStatus(200);
        $newToken = $refreshResponse->json('data.token');

        // Tenta usar o token antigo
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $oldToken])
                         ->getJson('/api/auth/me');

        $response->assertStatus(401);

        // Garante que o novo token funciona
        $responseWithNewToken = $this->withHeaders(['Authorization' => 'Bearer ' . $newToken])
                                     ->getJson('/api/auth/me');

        $responseWithNewToken->assertStatus(200);
    }

    // --- Testes de Categoria ---

    public function test_user_cannot_delete_category_with_tasks(): void
    {
        $auth = $this->authenticatedUser();
        $category = Category::factory()->create(['user_id' => $auth['user']->id]);
        Task::factory()->create([
            'user_id' => $auth['user']->id,
            'category_id' => $category->id
        ]);

        $response = $this->withHeaders($auth['headers'])
                         ->deleteJson("/api/categories/{$category->id}");

        // Assumindo que a API retorna 422 (Unprocessable Entity) ou 409 (Conflict)
        // para indicar que a exclusão não é permitida.
        $response->assertStatus(422);

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    }

    public function test_user_cannot_update_category_to_a_duplicate_name(): void
    {
        $auth = $this->authenticatedUser();
        $category1 = Category::factory()->create([
            'user_id' => $auth['user']->id,
            'name' => 'Nome Original'
        ]);
        $category2 = Category::factory()->create([
            'user_id' => $auth['user']->id,
            'name' => 'Nome Duplicado'
        ]);

        $response = $this->withHeaders($auth['headers'])
                         ->putJson("/api/categories/{$category1->id}", [
                             'name' => 'Nome Duplicado'
                         ]);

        $response->assertStatus(422)
                 ->assertJsonValidationErrors(['name']);
    }

    public function test_categories_list_is_paginated(): void
    {
        $auth = $this->authenticatedUser();

        // Criar mais categorias do que o limite de paginação (geralmente 15)
        Category::factory()->count(20)->create(['user_id' => $auth['user']->id]);

        $response = $this->withHeaders($auth['headers'])
                         ->getJson('/api/categories');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => ['data' => [], 'meta' => ['current_page', 'last_page', 'per_page', 'total']],
                     'message'
                 ])
                 ->assertJsonCount(15, 'data.data'); // Verifica se há 15 itens na primeira página
    }

    // --- Testes de Tarefa ---

    public function test_tasks_can_be_filtered_by_due_date_range(): void
    {
        $auth = $this->authenticatedUser();
        $category = Category::factory()->create(['user_id' => $auth['user']->id]);

        Task::factory()->create([
            'user_id' => $auth['user']->id, 'category_id' => $category->id,
            'due_date' => '2025-10-15', 'title' => 'Tarefa 1'
        ]);
        Task::factory()->create([
            'user_id' => $auth['user']->id, 'category_id' => $category->id,
            'due_date' => '2025-10-20', 'title' => 'Tarefa 2'
        ]);
        Task::factory()->create([
            'user_id' => $auth['user']->id, 'category_id' => $category->id,
            'due_date' => '2025-10-25', 'title' => 'Tarefa 3'
        ]);

        $response = $this->withHeaders($auth['headers'])
                         ->getJson('/api/tasks?due_date_after=2025-10-18&due_date_before=2025-10-22');

        $response->assertStatus(200)
                 ->assertJsonCount(1, 'data')
                 ->assertJsonFragment(['title' => 'Tarefa 2']);
    }

    public function test_task_creation_fails_with_invalid_data(): void
    {
        $auth = $this->authenticatedUser();
        $category = Category::factory()->create(['user_id' => $auth['user']->id]);

        // Data inválida
        $response = $this->withHeaders($auth['headers'])
                         ->postJson('/api/tasks', [
                             'title' => 'Teste Data Inválida', 'category_id' => $category->id,
                             'due_date' => '2025-02-30'
                         ]);
        $response->assertStatus(422)->assertJsonValidationErrors('due_date');

        // Status inválido
        $response = $this->withHeaders($auth['headers'])
                         ->postJson('/api/tasks', [
                             'title' => 'Teste Status Inválido', 'category_id' => $category->id,
                             'status' => 'invalid_status'
                         ]);
        $response->assertStatus(422)->assertJsonValidationErrors('status');

        // Prioridade inválida
        $response = $this->withHeaders($auth['headers'])
                         ->postJson('/api/tasks', [
                             'title' => 'Teste Prioridade Inválida', 'category_id' => $category->id,
                             'priority' => 'invalid_priority'
                         ]);
        $response->assertStatus(422)->assertJsonValidationErrors('priority');
    }

    public function test_tasks_list_is_paginated(): void
    {
        $auth = $this->authenticatedUser();
        $category = Category::factory()->create(['user_id' => $auth['user']->id]);

        // Criar mais tarefas do que o limite de paginação
        Task::factory()->count(20)->create([
            'user_id' => $auth['user']->id,
            'category_id' => $category->id
        ]);

        $response = $this->withHeaders($auth['headers'])
                         ->getJson('/api/tasks');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => ['data' => [], 'meta' => ['current_page', 'last_page', 'per_page', 'total']],
                     'message'
                 ])
                 ->assertJsonCount(15, 'data.data');
    }
}