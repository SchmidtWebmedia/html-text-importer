<?php

declare(strict_types=1);

namespace SchmidtWebmedia\HtmlTextImporter\Command;

use InvalidArgumentException;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdatePlan;
use SchmidtWebmedia\HtmlTextImporter\Model\UpdateStatus;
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
            ->addOption('section-index', null, InputOption::VALUE_NONE, 'Enable section indexes for created and matched update elements')
            ->addOption('update', null, InputOption::VALUE_NONE, 'Update uniquely matched text elements and insert new sections')
            ->addOption('clean', null, InputOption::VALUE_NONE, 'Replace all native text elements in the target scope, except preserved UIDs')
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED, 'Content element UIDs to exclude from --clean, comma-separated')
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
            $update = (bool)$input->getOption('update');
            $clean = (bool)$input->getOption('clean');
            $replace = $this->uidList($input->getOption('replace'), 'replace');
            if ($clean && ($update || $replace !== [])) {
                throw new InvalidArgumentException('--clean cannot be combined with --update or --replace.');
            }
            if ($update && $replace !== []) {
                throw new InvalidArgumentException('--update and --replace cannot be combined.');
            }
            $preserve = $this->uidList($input->getOption('preserve'), 'preserve');
            $exclude = $this->uidList($input->getOption('exclude'), 'exclude');
            if ($exclude !== [] && !$clean) {
                throw new InvalidArgumentException('--exclude requires --clean.');
            }
            $preserve = array_values(array_unique(array_merge($preserve, $exclude)));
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
            $mode = $clean ? 'clean' : ($update ? 'update' : 'import');
            $modeLabel = $dryRun ? ($mode === 'import' ? 'dry-run' : $mode . ' (dry-run)') : $mode;
            $io->definitionList(
                ['Source' => OutputFormatter::escape($file)],
                ['Target page UID' => (string)$page],
                ['Column / Language' => $colPos . ' / ' . $language],
                ['Split levels' => OutputFormatter::escape(implode(', ', $levels))],
                ['Mode' => $modeLabel],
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
            if ($update) {
                $plan = $this->importer->planUpdate(
                    $parsed,
                    $page,
                    $colPos,
                    $language,
                    (bool)$input->getOption('section-index'),
                    $preserve,
                );
                return $this->runUpdate($io, $plan, $dryRun, count($parsed->warnings));
            }
            $plan = $this->importer->plan(
                $parsed,
                $page,
                $colPos,
                $language,
                (bool)$input->getOption('section-index'),
                $replace,
                $preserve,
                $clean,
            );
            $io->section('Target page: ' . OutputFormatter::escape($plan->page['title']) . ' (UID: ' . $page . ')');
            if ($clean) {
                $io->text('All listed replacement records will be removed after the new content has been created successfully.');
            }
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

    private function runUpdate(SymfonyStyle $io, UpdatePlan $plan, bool $dryRun, int $warnings): int
    {
        $io->section('Target page: ' . OutputFormatter::escape($plan->page['title']) . ' (UID: ' . $plan->page['uid'] . ')');
        $counts = array_fill_keys(array_column(UpdateStatus::cases(), 'value'), 0);
        foreach ($plan->entries as $entry) {
            $counts[$entry->status->value]++;
            $line = '[' . $entry->status->value . '] ' . $entry->label;
            if ($entry->uid !== null) {
                $line .= ' (UID: ' . $entry->uid . ')';
            }
            if ($entry->status === UpdateStatus::Inserted) {
                if ($entry->afterEntry !== null) {
                    $line .= ' (after planned section "' . $plan->entries[$entry->afterEntry]->label . '")';
                } elseif ($entry->afterUid === 0) {
                    $line .= ' (at the beginning of the page)';
                } else {
                    $line .= ' (after UID: ' . $entry->afterUid . ')';
                }
            }
            if ($entry->detail !== '') {
                $line .= ' — ' . $entry->detail;
            }
            $io->text(OutputFormatter::escape($line));
        }
        $summary = [];
        foreach ($counts as $status => $count) {
            $summary[] = [$status => (string)$count];
        }
        $summary[] = ['Warnings' => (string)$warnings];
        $io->definitionList(...$summary);

        if ($plan->hasConflicts()) {
            $io->error('Resolve the update conflicts before applying the plan. No content records were changed.');
            return Command::FAILURE;
        }
        if ($dryRun || ($counts[UpdateStatus::Inserted->value] === 0 && $counts[UpdateStatus::Updated->value] === 0)) {
            $io->success('No database changes performed.');
            return Command::SUCCESS;
        }
        Bootstrap::initializeBackendAuthentication();
        $result = $this->importer->executeUpdate($plan);
        $io->definitionList(
            ['Inserted content UIDs' => implode(', ', $result->created) ?: '(none)'],
            ['Updated content UIDs' => implode(', ', $result->updated) ?: '(none)'],
        );
        if ($result->errors !== []) {
            $io->error($result->errors);
            $io->warning('Update stopped. Check the reported UIDs before retrying because completed operations may have been committed.');
            return Command::FAILURE;
        }
        $io->success('Update completed.');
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
