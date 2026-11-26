<?php namespace Tests\Unit;

use Hampel\Geoblock\Cli\Command\Config;
use Hampel\Geoblock\Cli\Command\UpdateDatabase;
use Hampel\Geoblock\Cli\Command\Validate;
use Symfony\Component\Console\Command\Command;
use Tests\TestCase;

/**
 * XenForo loads every add-on's command classes to list them, before any try/catch and before the
 * app exists, so one that cannot load stops cmd.php for the whole forum with nothing in the error
 * log - which is what 1.5.0 did on PHP 7.2. Every file under Cli/Command is walked, so a new command
 * is covered here without being named.
 *
 * tests/Feature/CommandsTest.php pins the command names, which a monitor calls; this pins that
 * XenForo's own runner accepts each class.
 */
class CommandClassesTest extends TestCase
{
	/**
	 * @return string[] every command class the add-on ships, each already proved loadable
	 */
	private function commandClasses(): array
	{
		return $this->assertConsoleCommandsLoad();
	}

	public function test_every_command_class_is_one_xenforo_can_load(): void
	{
		$classes = $this->commandClasses();

		// the walk should have found these, or it is looking in the wrong place
		foreach ([Config::class, Validate::class, UpdateDatabase::class] as $class)
		{
			$this->assertContains($class, $classes);
		}
	}

	public function test_no_command_depends_on_a_base_class_missing_from_xenforo_2_2(): void
	{
		foreach ($this->commandClasses() as $class)
		{
			$this->assertNotContains(
				'XF\Cli\Command\AbstractCommand',
				array_values(class_parents($class) ?: []),
				"{$class} extends XF\\Cli\\Command\\AbstractCommand, which XenForo 2.2 does not have"
			);
		}
	}

	public function test_no_command_redefines_run(): void
	{
		foreach ($this->commandClasses() as $class)
		{
			$this->assertSame(
				Command::class,
				(new \ReflectionMethod($class, 'run'))->getDeclaringClass()->getName(),
				"{$class} defines run(), which collides with Symfony's Command::run()"
			);
		}
	}
}
