<?php

namespace Hampel\Geoblock\Test;

abstract class AbstractTest
{
	/** @var \XF\App */
	protected $app;
	/** @var \XF\Admin\Controller\AbstractController */
	protected $controller;
	/** @var array<string, mixed> */
	protected $data;
	/** @var array<string, mixed> */
	protected $defaultData = [];
	/** @var array<int, array{type: string, message: string|\XF\Phrase}> */
	protected $messages = [];

	/** @var \Hampel\Geoblock\SubContainer\Maxmind */
	protected $api;

	/**
	 * @return bool Whether the test passed
	 */
	abstract public function run();

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		\XF\App $app,
		\XF\Admin\Controller\AbstractController $controller,
		array $data = []
	)
	{
		$this->app = $app;
		$this->controller = $controller;
		$this->data = $this->setupData($data);
		$this->api = $this->app->get('geoblock');
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	protected function setupData(array $data)
	{
		return array_merge($this->defaultData, $data);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getData()
	{
		return $this->data;
	}

	/**
	 * @return array<int, array{type: string, message: string|\XF\Phrase}>
	 */
	public function getMessages()
	{
		return $this->messages;
	}

	/**
	 * @return array<int, array{type: string, message: string|\XF\Phrase}>
	 */
	public function getErrorMessages()
	{
		return array_filter(
		$this->messages, function ($value) {
			return $value['type'] == 'error';
		}
		);
	}

	/**
	 * @return array<int, array{type: string, message: string|\XF\Phrase}>
	 */
	public function getSuccessMessages()
	{
		return array_filter(
		$this->messages, function ($value) {
			return $value['type'] == 'success';
		}
		);
	}

	/**
	 * @param string $type error or success
	 * @param string|\XF\Phrase $message
	 *
	 * @return void
	 */
	protected function message($type, $message)
	{
		$this->messages[] = compact('type', 'message');
	}

	/**
	 * @param string|\XF\Phrase $message
	 *
	 * @return void
	 */
	protected function errorMessage($message)
	{
		$this->message('error', $message);
	}

	/**
	 * @param string|\XF\Phrase $message
	 *
	 * @return void
	 */
	protected function successMessage($message)
	{
		$this->message('success', $message);
	}
}