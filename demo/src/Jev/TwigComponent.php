<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Jev;

use Symfony\AI\Platform\Bridge\Decision\Evaluation;
use Symfony\AI\Platform\Bridge\Decision\Question\NoulQuestion;
use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('jev')]
final class TwigComponent
{
    use DefaultActionTrait;

    public const MAX_LENGTH = 4000;

    #[LiveProp(writable: true)]
    public string $text = 'I love the new dashboard. The export button freezes when I click it. Could you fix it before Friday?';

    /** @var array<string, float> */
    #[LiveProp]
    public array $scores = [];

    #[LiveProp]
    public ?string $error = null;

    #[LiveProp]
    public string $evaluatedText = '';

    public function __construct(
        #[Autowire(service: 'ai.platform.typesafe')]
        private readonly PlatformInterface $platform,
    ) {
    }

    #[LiveAction]
    public function classify(): void
    {
        $this->scores = [];
        $this->evaluatedText = '';
        $this->error = null;
        $text = trim($this->text);
        if ('' === $text || mb_strlen($text) > self::MAX_LENGTH) {
            $this->error = 'Enter between 1 and 4,000 characters to classify.';

            return;
        }

        $questions = [
            'question' => new NoulQuestion('Does the writer ask for information or an explanation?'),
            'request' => new NoulQuestion('Does the writer ask someone to take an action?'),
            'suggestion' => new NoulQuestion('Does the writer propose an idea or a change to consider?'),
            'praise' => new NoulQuestion('Does the writer express appreciation or approval?'),
            'problem_report' => new NoulQuestion('Does the writer describe a specific problem they have observed?'),
        ];

        try {
            $answers = $this->platform->invoke('jev-latest', new Evaluation($text, $questions))->asObject();
            $scores = [];
            foreach (array_keys($questions) as $label) {
                $scores[$label] = $answers->getNoul($label)->getProbability();
            }
        } catch (ExceptionInterface|HttpExceptionInterface) {
            $this->error = 'Jev could not score this text. Please try again.';

            return;
        }

        arsort($scores);
        $this->scores = $scores;
        $this->evaluatedText = $text;
    }
}
