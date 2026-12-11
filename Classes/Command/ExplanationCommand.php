<?php

declare(strict_types=1);

namespace SFC\Staticfilecache\Command;

use SFC\Staticfilecache\Service\ExplanationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'staticfilecache:explanation',
    description: 'What if: check whether the given page uid or URI would be cached and explain why not. The cache tables are not used.',
)]
class ExplanationCommand extends AbstractCommand
{
    public function __construct(protected ExplanationService $explanationService)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('pageUidOrUri', InputArgument::REQUIRED, 'The uid of the page or a full URI incl. scheme and host (e.g. https://www.example.com/page/)')
            ->addOption('language', 'l', InputOption::VALUE_REQUIRED, 'The language id, if a page uid is given', '0')
            ->addOption('request', 'r', InputOption::VALUE_NONE, 'Additionally call the URI as dry run: the frontend renders the page and evaluates all rules, but does not write to the cache')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $argument = trim((string) $input->getArgument('pageUidOrUri'));
        $language = (string) $input->getOption('language');

        $isPageUid = ctype_digit($argument) && (int) $argument > 0;
        $isUri = false !== filter_var($argument, FILTER_VALIDATE_URL) && \in_array(parse_url($argument, PHP_URL_SCHEME), ['http', 'https'], true);
        if ((!$isPageUid && !$isUri) || !ctype_digit($language)) {
            $io->error('The argument has to be a page uid (positive integer) or a full URI incl. scheme and host. The language has to be a language id.');

            return self::INVALID;
        }

        try {
            $target = $isPageUid
                ? $this->explanationService->resolvePage((int) $argument, (int) $language)
                : $this->explanationService->resolveUri($argument);
        } catch (\Throwable $exception) {
            $io->error('Could not resolve "' . $argument . '": ' . $exception->getMessage());

            return self::FAILURE;
        }

        $io->title('StaticFileCache explanation');
        $io->definitionList(
            ['URI' => $target['uri']],
            ['Page' => (string) $target['pageUid']],
            ['Site' => $target['site']->getIdentifier()],
            ['Language' => $target['language']->getTitle() . ' (' . $target['language']->getLanguageId() . ')'],
        );

        $static = $this->explanationService->evaluateStatic($target);
        $io->section('Static check (anonymous visitor, without rendering)');
        $this->renderResult($io, $static['cachable'], $static['explanation']);
        $io->note('Rules that need the rendered page (e.g. not cached content elements, the response code, the TypoScript configuration) are not part of the static check. Use --request to check the rendered page.');

        if (!$input->getOption('request')) {
            return self::SUCCESS;
        }

        $io->section('Frontend dry run (' . $target['uri'] . ')');
        try {
            $dryRun = $this->explanationService->evaluateRequest($target['uri']);
        } catch (\Throwable $exception) {
            $io->error('The request failed: ' . $exception->getMessage());

            return self::FAILURE;
        }

        $io->writeln('Status code: ' . $dryRun['statusCode']);
        if (null === $dryRun['cachable']) {
            $io->warning([
                'The response has no StaticFileCache dry run result.',
                'The request did not reach the StaticFileCache middleware of the rendered page, e.g. because of a redirect, an error, ' .
                'a static file delivered by a proxy or a different encryption key / time of the web server.',
            ]);

            return self::FAILURE;
        }

        $this->renderResult($io, $dryRun['cachable'], $dryRun['explanation']);

        return self::SUCCESS;
    }

    /**
     * @param array<int|string, string> $explanation
     */
    protected function renderResult(SymfonyStyle $io, bool $cachable, array $explanation): void
    {
        if ($cachable) {
            $io->success('The page would be cached.');

            return;
        }

        $io->error('The page would not be cached.');
        $rows = [];
        foreach ($explanation as $key => $message) {
            $rows[] = \is_string($key) ? [$this->getShortRuleName($key), $message] : [$message];
        }
        if ([] !== $rows) {
            $io->table(\count($rows[0]) > 1 ? ['Rule', 'Explanation'] : ['Explanation'], $rows);
        }
    }

    protected function getShortRuleName(string $key): string
    {
        // Keys are the listener class names, sometimes with a suffix (e.g. "Class:INT_SCRIPT.123")
        [$class, $suffix] = array_pad(explode(':', $key, 2), 2, '');
        $position = strrpos($class, '\\');
        $short = false === $position ? $class : substr($class, $position + 1);

        return '' === $suffix ? $short : $short . ' (' . $suffix . ')';
    }
}
