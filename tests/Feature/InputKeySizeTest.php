<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInputKeySize;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class InputKeySizeTest extends TestCase
{
    public function test_amplified_json_is_rejected_before_public_route_handling(): void
    {
        // Un cuerpo pequeño amplifica los prefijos a más de 20 MiB.
        $body = json_encode([str_repeat('x', 4096) => array_fill(0, 6000, 0)]);
        $this->assertLessThan(20000, strlen($body));

        $this->call('GET', '/api/v1/mux/health', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body)->assertStatus(413);
    }

    public function test_budget_includes_nested_keys_and_both_query_and_body_at_exact_limit(): void
    {
        $middleware = new class extends ValidateInputKeySize {
            protected $maxKeyBytes = 20;
        };
        $body = "{\n  \"foo\": {\"bar\": \" value \"}\n}";
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        // "foo" (3) + "foo.bar" (7) + query (10) = 20.
        $request->query->set('1234567890', 'value');
        $middleware->handle($request, function ($checked) use ($body) {
            $this->assertSame($body, $checked->getContent());
            $this->assertSame(' value ', $checked->input('foo.bar'));
        });

        $request->query->replace(['12345678901' => 'value']);
        $this->expectException(PostTooLargeException::class);
        $middleware->handle($request, function () {
            $this->fail('El límite acumulado debe impedir el siguiente middleware.');
        });
    }

    public function test_budget_resets_between_requests_and_preserves_multipart_file(): void
    {
        $middleware = new class extends ValidateInputKeySize {
            protected $maxKeyBytes = 10;
        };
        $file = UploadedFile::fake()->create('clase.mp4', 10, 'video/mp4');
        for ($i = 0; $i < 2; $i++) {
            $request = Request::create('/', 'POST', ['title' => '  Mi clase  '], [], ['video' => $file]);
            $request->query->set('extra', '1');
            $middleware->handle($request, function ($checked) use ($file) {
                $this->assertSame($file, $checked->file('video'));
                $this->assertSame('  Mi clase  ', $checked->input('title'));
            });
        }
    }
}
