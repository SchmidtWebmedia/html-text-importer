<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Command;

use InvalidArgumentException;
use SchmidtWebmedia\HtmlTextImporter\Service\ContentImporter;
use SchmidtWebmedia\HtmlTextImporter\Service\HtmlParser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;
use TYPO3\CMS\Core\Core\Bootstrap;

final class ImportCommand extends Command
{
    public function __construct(
        private readonly HtmlParser $parser,
        private readonly ContentImporter $importer,
    ) {
        parent::__construct('html:import');
    }

    protected function configure(): void
    {
        $this->setDescription('Import local HTML into native TYPO3 text content elements')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to a local UTF-8 HTML file')
            ->addOption('page', null, InputOption::VALUE_REQUIRED, 'UID of the target page')
            ->addOption('col-pos', null, InputOption::VALUE_REQUIRED, 'Target column position', '0')
            ->addOption('language', null, InputOption::VALUE_REQUIRED, 'Target language ID', '0')
            ->addOption('split-level', null, InputOption::VALUE_REQUIRED, 'Heading levels h1 through h6, comma-separated', 'h2')
            ->addOption('skip-h1', null, InputOption::VALUE_NONE, 'Skip the leading H1 document title')
            ->addOption('section-index', null, InputOption::VALUE_NONE, 'Enable section indexes for imported elements')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Analyze and validate without changing records')
            ->addOption('replace', null, InputOption::VALUE_REQUIRED, 'Native text element UIDs to replace, comma-separated')
            ->addOption('preserve', null, InputOption::VALUE_REQUIRED, 'Existing element UIDs to keep, comma-separated');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('HTML Text Importer');
        try {
            $file = (string)$input->getOption('file');
            $localPath = $file !== '' ? realpath($file) : false;
            if ($localPath === false || !is_file($localPath) || !is_readable($localPath)) {
                throw new InvalidArgumentException('Provide a readable local HTML file with --file.');
            }
            $page = $this->integer($input->getOption('page'), 'page', 1);
            $colPos = $this->integer($input->getOption('col-pos'), 'col-pos', PHP_INT_MIN);
            $language = $this->integer($input->getOption('language'), 'language', 0);
            $replace = $this->uidList($input->getOption('replace'), 'replace');
            $preserve = $this->uidList($input->getOption('preserve'), 'preserve');
            if (array_intersect($replace, $preserve) !== []) {
                throw new InvalidArgumentException(
                    'The same content UID cannot be selected for replacement and preservation.'
                );
            }
            $requestedLevels = explode(',', (string)$input->getOption('split-level'));
            $levels = array_values(array_unique(array_map('trim', $requestedLevels)));
            $dryRun = (bool)$input->getOption('dry-run');
            $html = file_get_contents($localPath);
            if ($html === false) {
                throw new InvalidArgumentException('The local HTML file could not be read.');
            }
            $io->definitionList(
                ['Source' => OutputFormatter::escape($file)],
                ['Target page UID' => (string)$page],
                ['Column / Language' => $colPos . ' / ' . $language],
                ['Split levels' => OutputFormatter::escape(implode(', ', $levels))],
                ['Mode' => $dryRun ? 'dry-run' : 'import'],
            );
            $parsed = $this->parser->parse($html, $levels, (bool)$input->getOption('skip-h1'));
            if ($parsed->headings !== []) {
                $io->section('Recognized headings');
                $io->listing(array_map([OutputFormatter::class, 'escape'], $parsed->headings));
            }
            foreach ($parsed->warnings as $warning) {
                $io->warning($warning);
            }
            if ($parsed->errors !== []) {
                $io->error($parsed->errors);
                $io->text('No database changes performed.');
                return Command::FAILURE;
            }
            $plan = $this->importer->plan(
                $parsed,
                $page,
                $colPos,
                $language,
                (bool)$input->getOption('section-index'),
                $replace,
                $preserve,
            );
            $io->section('Target page: ' . OutputFormatter::escape($plan->page['title']) . ' (UID: ' . $page . ')');
            foreach ($plan->sections as $section) {
                $label = $section->header !== '' ? $section->header : '(bodytext without native header)';
                $io->text('[NEW] ' . OutputFormatter::escape($label));
            }
            foreach ($plan->preserve as $record) {
                $io->text('[KEEP] ' . OutputFormatter::escape($record['header']) . ' (UID: ' . $record['uid'] . ')');
            }
            foreach ($plan->replace as $record) {
                $io->text('[REPLACE] ' . OutputFormatter::escape($record['header']) . ' (UID: ' . $record['uid'] . ')');
            }
            $io->definitionList(
                ['Content elements to create' => (string)count($plan->sections)],
                ['Content elements to preserve' => (string)count($plan->preserve)],
                ['Content elements to replace' => (string)count($plan->replace)],
                ['Warnings' => (string)count($parsed->warnings)],
            );
            if ($dryRun) {
                $io->success('No database changes performed.');
                return Command::SUCCESS;
            }
            Bootstrap::initializeBackendAuthentication();
        } catch (InvalidArgumentException $exception) {
            $io->error($exception->getMessage());
            $io->text('No database changes performed.');
            return Command::INVALID;
        } catch (Throwable $exception) {
            $io->error($exception->getMessage());
            return Command::FAILURE;
        }

        $result = $this->importer->execute($plan);
        $io->definitionList(
            ['Created content UIDs' => implode(', ', $result->created) ?: '(none)'],
            ['Deleted content UIDs' => implode(', ', $result->deleted) ?: '(none)'],
        );
        if ($result->errors !== []) {
            $io->error($result->errors);
            $io->warning(
                'Import stopped. Check the reported UIDs before retrying because completed operations may have been committed.'
            );
            return Command::FAILURE;
        }
        $io->success('Import completed.');
        return Command::SUCCESS;
    }

    private function integer(mixed $value, string $option, int $minimum): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]);
        if ($integer === false) {
            throw new InvalidArgumentException('Invalid integer for --' . $option . '.');
        }
        return $integer;
    }

    /** @return list<int> */
    private function uidList(?string $value, string $option): array
    {
        if ($value === null) {
            return [];
        }
        $uids = [];
        foreach (explode(',', $value) as $uid) {
            $uids[] = $this->integer(trim($uid), $option, 1);
        }
        return array_values(array_unique($uids));
    }
}
