<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * Adds calls to WorldsTrace to a program's source, without adding or moving
 * any line: a call before each statement, and one as each function starts and
 * ends.
 */
final class Instrumenter extends NodeVisitorAbstract
{
    // Statements that declare something, which PHP needs where they are, or
    // which never run.
    private const UNTRACED = [
        Stmt\Function_::class, Stmt\Class_::class, Stmt\Interface_::class, Stmt\Trait_::class,
        Stmt\Enum_::class, Stmt\Declare_::class, Stmt\Namespace_::class, Stmt\Use_::class,
        Stmt\GroupUse::class, Stmt\Nop::class, Stmt\InlineHTML::class, Stmt\HaltCompiler::class,
        Stmt\Const_::class,
    ];

    /** @var array<int, string> text to insert, by position in the source */
    private array $insertions = [];

    /** @var list<\PhpParser\Token> */
    private array $tokens = [];

    public static function instrument(string $source): ?string
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        try {
            $statements = $parser->parse($source);
        } catch (\PhpParser\Error) {
            return null;
        }

        $instrumenter = new self();
        $instrumenter->tokens = $parser->getTokens();
        $traverser = new NodeTraverser($instrumenter);
        $traverser->traverse([new Stmt\Block($statements ?? [])]);

        return $instrumenter->apply($source);
    }

    public function enterNode(Node $node): null
    {
        if (($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod || $node instanceof Node\Expr\Closure)
            && $node->stmts !== null) {
            $this->traceFunction($node);
        }
        if (!$node instanceof Stmt\ClassLike && property_exists($node, 'stmts') && is_array($node->stmts)) {
            foreach ($node->stmts as $statement) {
                $this->traceStatement($statement);
            }
        }
        if ($node instanceof Stmt\For_ || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_) {
            $this->traceCondition($node);
        }
        if ($node instanceof Stmt\If_ || $node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_
            || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_ || $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_) {
            $this->braceSingleStatement($node);
        }

        return null;
    }

    private function traceStatement(Node $statement): void
    {
        foreach (self::UNTRACED as $class) {
            if ($statement instanceof $class) {
                return;
            }
        }
        $this->insert($statement->getStartFilePos(), sprintf('\WorldsTrace::line(%d, get_defined_vars()); ', $statement->getStartLine()));
    }

    // A loop's condition runs again before each pass, so each pass is a run of its line.
    private function traceCondition(Node $node): void
    {
        $call = static fn (Node $condition): string
            => sprintf('\WorldsTrace::line(%d, get_defined_vars())', $condition->getStartLine());
        if ($node instanceof Stmt\For_) {
            // The step, such as $i++, runs before the condition, and is part of the line too.
            foreach ([$node->loop, $node->cond] as $expressions) {
                if ($expressions !== []) {
                    $this->insert($expressions[0]->getStartFilePos(), $call($expressions[0]) . ', ');
                }
            }
            return;
        }
        $this->insert($node->cond->getStartFilePos(), $call($node->cond) . ' || (', true);
        $this->insert($node->cond->getEndFilePos() + 1, ')');
    }

    // A body written without braces, as in "if ($x) move();", gets braces, so
    // the added call stays part of the body.
    private function braceSingleStatement(Node $node): void
    {
        if (count($node->stmts) !== 1) {
            return;
        }
        $statement = $node->stmts[0];
        $before = $this->tokenBefore($statement->getStartTokenPos());
        if ($before === null || in_array($before->text, ['{', ':'], true)) {
            return;
        }
        $this->insert($statement->getStartFilePos(), '{ ', true);
        $this->insert($statement->getEndFilePos() + 1, ' }');
    }

    private function traceFunction(Node $node): void
    {
        $open = $this->openingBrace($node);
        $close = $node->getEndFilePos();
        $this->insert($open + 1, sprintf(' \WorldsTrace::enter(%d, get_defined_vars()); try {', $node->getStartLine()));
        // An empty body, as in "function walk() {}", starts and ends at the same place, so its end goes after its start.
        $this->insert($close, '} finally { \WorldsTrace::leave(get_defined_vars()); } ', $close !== $open + 1);
    }

    // The body's opening brace is the first "{" after the parameters and the return type.
    private function openingBrace(Node $node): int
    {
        $after = $node->getStartTokenPos();
        foreach ([...$node->params, $node->returnType ?? null, ...($node->uses ?? [])] as $part) {
            if ($part !== null) {
                $after = max($after, $part->getEndTokenPos());
            }
        }
        for ($index = $after + 1; $index < count($this->tokens); $index++) {
            if ($this->tokens[$index]->text === '{') {
                return $this->tokens[$index]->pos;
            }
        }
        throw new \LogicException('A function has no body.');
    }

    private function tokenBefore(int $index): ?\PhpParser\Token
    {
        for ($index--; $index >= 0; $index--) {
            if (!$this->tokens[$index]->isIgnorable()) {
                return $this->tokens[$index];
            }
        }
        return null;
    }

    // At one position, text that closes something goes before text that opens something.
    private function insert(int $position, string $text, bool $first = false): void
    {
        $existing = $this->insertions[$position] ?? '';
        $this->insertions[$position] = $first ? $text . $existing : $existing . $text;
    }

    private function apply(string $source): string
    {
        krsort($this->insertions);
        foreach ($this->insertions as $position => $text) {
            $source = substr($source, 0, $position) . $text . substr($source, $position);
        }
        return $source;
    }
}
