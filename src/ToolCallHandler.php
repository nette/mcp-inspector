<?php declare(strict_types=1);

namespace Nette\McpInspector;

use Mcp\Schema\Content\Content;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Exception\RegistryException;
use Mcp\Server\Exception\ToolCallException;
use Nette\Utils\AssertionException;
use Nette\Utils\Json;
use function is_array, is_object, sprintf;


/**
 * Runs every tool call: converts anything a tool throws into a ToolCallException (rendered as an error result
 * the model can react to, instead of an opaque JSON-RPC error), appends `_notice` to results of #[UntrustedData] tools,
 * and `_warning` when the last rebuild of the application container failed, so the model knows the data is stale.
 * Secrets are hidden in every result and error message, since all of them leave the machine.
 */
final readonly class ToolCallHandler implements ReferenceHandlerInterface
{
	public function __construct(
		private ReferenceHandlerInterface $handler,
		private AppContainer $app,
		private Redactor $redactor,
	) {
	}


	/**
	 * @param  array<string, mixed>  $arguments
	 */
	public function handle(ElementReference $reference, array $arguments): mixed
	{
		try {
			$result = $this->handler->handle($reference, $arguments);
		} catch (\Throwable $e) {
			$message = match (true) {
				// clean caller-input message
				$e instanceof ToolCallException,
				$e instanceof \InvalidArgumentException,
				$e instanceof AssertionException,
				$e instanceof RegistryException
					=> $e->getMessage(),
				default => sprintf('%s (%s in %s:%d)', $e->getMessage(), $e::class, basename($e->getFile()), $e->getLine()),
			};
			throw new ToolCallException($this->hide($message), 0, $e);
		}

		if (
			is_object($result)
			&& !$result instanceof Content
		) { // a result object becomes the JSON the client sees, so the fields below can be appended
			$result = Json::decode(Json::encode($result), forceArrays: true);
		}
		if (!is_array($result)) {
			return $this->hide($result);
		}

		if (
			$reference->handler instanceof \Closure
			&& new \ReflectionFunction($reference->handler)->getAttributes(UntrustedData::class)
		) {
			$result['_notice'] = UntrustedData::Notice;
		}

		$error = $this->app->getLastError();
		if ($error !== null) {
			$result['_warning'] = sprintf(
				'Container rebuild failed (%s: %s). Showing data from the last successful build. Fix and re-run to refresh.',
				$error::class,
				$error->getMessage(),
			);
		}

		return $this->hide($result);
	}


	/**
	 * Hides secrets by their keys, and the values of the application's secret parameters wherever they appear.
	 */
	private function hide(mixed $data): mixed
	{
		$redactor = clone $this->redactor;
		$redactor->collectValues($this->app->getCurrent()?->getParameters() ?? []);
		return $redactor->hide($data);
	}
}
