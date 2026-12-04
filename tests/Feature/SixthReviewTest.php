<?php

namespace ZeeshanElahi\AiGuard\Tests\Feature;

use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use ZeeshanElahi\AiGuard\GuardContext;
use ZeeshanElahi\AiGuard\Middleware\GuardOutput;
use ZeeshanElahi\AiGuard\Tests\TestCase;

class SixthReviewTest extends TestCase
{
	/**
	 * Replacing an identifier puts square brackets in front of what follows it, so it has to
	 * happen before links are checked.
	 */
	public function test_redacting_an_identifier_cannot_create_an_image(): void
	{
		config(['app.url' => 'https://shop.example.com', 'ai-guard.audit.enabled' => false]);
		$guard = new class(['/ORD-\d{5}/' => []]) extends GuardOutput
		{
			public function checkNow(StepResponse $response): void
			{
				$this->check($response, null, app(GuardContext::class));
			}
		};
		$response = new StepResponse('', [], FinishReason::Stop, new TextUsage, new Meta('openai', 'test'));
		$response->structured = ['note' => '!ORD-99999(&#47;&#47;evil.test/SECRET)'];

		$guard->checkNow($response);

		$this->assertStringNotContainsString('evil', $response->structured['note']);
		$this->assertStringNotContainsString('ORD-99999', $response->structured['note']);
	}
}
