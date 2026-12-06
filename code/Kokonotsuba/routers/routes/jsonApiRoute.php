<?php

namespace Kokonotsuba\routers\routes;

use Kokonotsuba\routers\route;
use Kokonotsuba\error\BoardException;
use Kokonotsuba\request\request;
use Throwable;

class jsonApiRoute implements route {
	public function __construct(
		private array $allowedClasses,
		private readonly request $request
	) {}

	public function handle(): void {
		// get the API switch, used to determine which api to run
		$apiEndpoint = $this->request->getParameter('apiEndpoint');

		// throw exception if null, not a string, or empty
		// it should ONLY be a label for a api route like 'board' for the board API, or 'thread' for the thread api
		// any further requests can be handled by the associated API classes themselves.
		// Those classes mainly handle the filesystem side of API management - but can also handle some aspects of the request
		// this class/method is just meant to sent off requests to the correct api handler
		$this->validateEndpoint($apiEndpoint, "Invalid API endpoint route!");

		// get the endpoint page
		// endpointPage is essentially a value to represent a sub-page
		// so apiEndpoint represetnts which endpoint to use. But endpointPage what to do in that api
		// e.g:
		// apiEndpoint = 'board'
		// endpointPage = 'boardList'
		// which will get the board list from the board API
		$endpointPage = $this->request->getParameter('endpointPage');

		// validate specific endpoint page as well
		$this->validateEndpoint($endpointPage, "Invalid endpoint page!");

		// run the switch to route the request
		$this->invokeApi($apiEndpoint, $endpointPage);
	}

	/**
	 * Reject anything that is not a non-empty string.
	 *
	 * @param mixed $apiEndpoint The raw request value
	 * @param string $errorMessage Message for the thrown exception
	 * @return void
	 * @throws BoardException When the value is missing, empty or not a string
	 */
	private function validateEndpoint(mixed $apiEndpoint, string $errorMessage): void {
		// only a non-empty string can name an endpoint
		if(!is_string($apiEndpoint) || $apiEndpoint === '') {
			throw new BoardException($errorMessage);
		}
	}

	/**
	 * Look the endpoint up in the allow-list and run it.
	 *
	 * @param string $apiEndpoint Allow-list key, e.g. 'boardApi'
	 * @param string $endpointPage Sub-page handed to the API's invoke()
	 * @return void
	 */
	private function invokeApi(string $apiEndpoint, string $endpointPage): void {
		// resolve against the allow-list only, never against class names
		$apiClass = $this->getAllowedApi($apiEndpoint);

		// hand off to the API handler
		$this->invokeApiMethod($apiClass, $endpointPage);
	}

	/**
	 * Fetch a registered API handler by its allow-list key.
	 *
	 * @param string $apiEndpoint Allow-list key
	 * @return object The API handler
	 * @throws BoardException When the key is not registered (404)
	 */
	private function getAllowedApi(string $apiEndpoint): object {
		// the key must be registered and hold a handler with invoke()
		$apiClass = $this->allowedClasses[$apiEndpoint] ?? null;

		// unknown or unusable endpoint
		if(!is_object($apiClass) || !method_exists($apiClass, 'invoke')) {
			throw new BoardException("Unknown API endpoint.", 404);
		}

		return $apiClass;
	}

	/**
	 * Safely invoke the API class's invoke() method.
	 *
	 * @param object $apiClass The API handler
	 * @param string $endpointPage Sub-page handed to invoke()
	 * @return void
	 */
	private function invokeApiMethod(object $apiClass, string $endpointPage): void
	{
		try {
			$apiClass->invoke($endpointPage);
		} catch (Throwable $e) {
			throw new BoardException("Error while invoking API: " . $e->getMessage(), 0, $e);
		}
	}

}
