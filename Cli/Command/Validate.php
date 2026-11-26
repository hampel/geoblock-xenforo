<?php namespace Hampel\Geoblock\Cli\Command;

use Hampel\Geoblock\Check\HealthCheck;
use Hampel\Geoblock\Cli\RendersReport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prove this forum can actually geoblock a registration: that there is a database, that it opens,
 * that it is not stale, that a lookup through it returns a country, and that some decision would
 * be taken on the answer. It also says which of MaxMind's two download endpoints the forum is on,
 * which is the one thing here that is about the future rather than about now.
 *
 * **The checks live in `Check\HealthCheck`, and this command only renders them**, because the
 * Admin API runs the same checks over HTTP and one class is what keeps the two from drifting. A
 * check added there is rendered here and declared in `Listener::adminApiValidate()` in the same
 * commit; `tests/Unit/ValidateDeclarationTest.php` fails until both are done.
 *
 * It writes nothing and sends nothing. It still accepts --unattended, which does nothing here.
 * Every validate takes the flag so that one command line - validate --strict --unattended - runs
 * against every add-on; a command without it would fail that line on an unknown option rather
 * than run its checks.
 */
class Validate extends Command
{
	use RendersReport;

	/**
	 * @return void
	 */
	protected function configure()
	{
		$this
			->setName('geoblock:validate')
			->setDescription('Check that this forum can look up a country and act on it')
			->addOption('strict', null, InputOption::VALUE_NONE,
				'Exit 2 when there are warnings but no failures')
			->addOption('unattended', null, InputOption::VALUE_NONE,
				'Accepted for consistency with every other validate command. This one sends nothing, so it skips nothing');
	}

	protected function errorLogPrefix(): string
	{
		return 'Geoblock: ';
	}

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		$this->report = $output;
		$app = \XF::app();
		$checks = new HealthCheck($app);

		$this->heading('Geoblock');
		$addOn = $app->addOnManager()->getById('Hampel/Geoblock');
		$this->detail('add-on', $addOn ? $this->versionString($addOn->getJson()) : '');
		$this->detail('XenForo', \XF::$version);

		$this->checkSection('Configuration');
		$this->rows('test mode', [$checks, 'testMode']);
		$this->rows('updates', [$checks, 'updates']);
		$this->rows('endpoint', [$checks, 'endpoint']);

		$this->checkSection('Database');
		$this->rows('database', [$checks, 'database']);
		$this->rows('database age', [$checks, 'age']);
		$this->rows('lookup', [$checks, 'lookup']);

		$this->checkSection('Decisions');
		$this->rows('decisions', [$checks, 'decisions']);

		$this->report->writeln('');

		return $this->checkExitCode((bool) $input->getOption('strict'));
	}

	/**
	 * Renders what one check returned, each row through the marker its outcome names. A check that
	 * throws is logged and printed as a failure under the label given here, by probe().
	 */
	private function rows(string $label, callable $check): void
	{
		// probe() returns whatever the check returned, which HealthCheck declares; the trait is a
		// copy of Hampel/Monolog's and stays untyped here, so the type is restated rather than inferred
		/** @var array<int, array{string, string, string}>|null $rows */
		$rows = $this->probe($label, $check);

		foreach ($rows ?? [] as $row)
		{
			[$outcome, $rowLabel, $detail] = $row;

			switch ($outcome)
			{
				case HealthCheck::OK: $this->checkOk($rowLabel, $detail); break;
				case HealthCheck::WARN: $this->checkWarn($rowLabel, $detail); break;
				case HealthCheck::FAIL: $this->checkFail($rowLabel, $detail); break;
				default: $this->checkSkip($rowLabel, $detail);
			}
		}
	}

	/**
	 * @param array<string, mixed> $json addon.json, as the add-on manager read it
	 */
	private function versionString(array $json): string
	{
		return is_string($json['version_string'] ?? null) ? $json['version_string'] : '';
	}
}
