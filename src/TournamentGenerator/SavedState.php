<?php

declare(strict_types=1);

namespace TournamentGenerator;

use Closure;
use Throwable;
use TournamentGenerator\Exception\InvalidStateException;

/**
 * A map or list in a saved state. Whatever is read from it is checked, and a refusal names the path in the state,
 * for example rounds.0.groups.1.entrants.
 */
final readonly class SavedState
{
    /**
     * @internal a tournament makes it from the array it's loaded from
     *
     * @param array<mixed>                    $data
     * @param array<Group>                    $groups those of the rounds before, by id, which a rule can refer to
     * @param null|Closure(int|string):?Group $find   for a plan with categories: gives the group a rule refers to
     */
    public function __construct(
        private array $data,
        private Rules $rules,
        private string $path = '',
        private array $groups = [],
        private ?Closure $find = null,
    ) {}

    /**
     * @internal
     *
     * @param array<Group> $groups by id
     */
    public function withGroups(array $groups) : self {
        return new self($this->data, $this->rules, $this->path, $groups);
    }

    /**
     * @internal
     *
     * @param Closure(int|string):?Group $find gives a group that isn't among the known ones, if there is one
     */
    public function withFinder(Closure $find) : self {
        return new self($this->data, $this->rules, $this->path, $this->groups, $find);
    }

    /**
     * The same map, named by another path in refusals: where it was before the state was converted.
     *
     * @internal
     */
    public function at(string $path) : self {
        return new self($this->data, $this->rules, $path, $this->groups, $this->find);
    }

    /**
     * @internal
     */
    public function has(int|string $key) : bool {
        return array_key_exists($key, $this->data);
    }

    /**
     * The value as it is, for what the other methods don't cover. Whoever reads it has to check it.
     */
    public function value(int|string $key) : mixed {
        return array_key_exists($key, $this->data) ? $this->data[$key] : throw $this->invalid('is missing.', $key);
    }

    public function isNull(int|string $key) : bool {
        return null === $this->value($key);
    }

    public function int(int|string $key) : int {
        $value = $this->value($key);

        return is_int($value) ? $value : throw $this->wrong($key, 'a whole number', $value);
    }

    public function string(int|string $key) : string {
        $value = $this->value($key);

        return is_string($value) ? $value : throw $this->wrong($key, 'a text', $value);
    }

    public function bool(int|string $key) : bool {
        $value = $this->value($key);

        return is_bool($value) ? $value : throw $this->wrong($key, 'true or false', $value);
    }

    /**
     * An id of an entrant or a group.
     */
    public function id(int|string $key) : int|string {
        $value = $this->value($key);

        return is_int($value) || is_string($value) ? $value : throw $this->wrong($key, 'a whole number or a text', $value);
    }

    /**
     * @return list<int>
     */
    public function ints(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->int(...), array_keys($list->data));
    }

    /**
     * @return list<string>
     */
    public function strings(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->string(...), array_keys($list->data));
    }

    /**
     * @return list<list<int>> a list of lists of whole numbers
     */
    public function intLists(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->ints(...), array_keys($list->data));
    }

    /**
     * @return list<int|string>
     */
    public function ids(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->id(...), array_keys($list->data));
    }

    /**
     * The group of an earlier round whose id is saved at the key.
     */
    public function group(int|string $key) : Group {
        $id = $this->id($key);
        $group = $this->groups[$id] ?? (null === $this->find ? null : ($this->find)($id));

        // Not the text "7" for the group 7, or the id would come back with another type
        return $group?->id === $id
            ? $group
            : throw $this->invalid(sprintf('there is no group %s in an earlier round.', Id::shown($id)), $key);
    }

    /**
     * @return list<Group> the groups of earlier rounds whose ids are saved in the list at the key
     */
    public function groups(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->group(...), array_keys($list->data));
    }

    /**
     * The group whose id is saved at the key, in a round that has started.
     *
     * @internal
     *
     * @param array<int,mixed> $finished by the index of each finished round
     */
    public function startedGroup(int|string $key, Plan $plan, array $finished) : Group {
        $id = $this->id($key);
        $group = $plan->groups[$id] ?? null;
        // Not the text "7" for the group 7, or the id would come back with another type
        if ($group?->id !== $id) {
            throw $this->invalid(sprintf('the plan has no group %s.', Id::shown($id)), $key);
        }
        $round = $plan->roundOf($id);
        if (!$plan->hasStarted($round, $finished)) {
            throw $this->invalid(
                sprintf("group %s is in %s, which hasn't started.", Id::shown($id), $plan->roundName($round)),
                $key,
            );
        }

        return $group;
    }

    /**
     * Refuses saved ids of which one isn't allowed or is there twice.
     *
     * @internal
     *
     * @param list<int|string>           $ids     read from the list at the key
     * @param array<int|OpenSpot|string> $allowed who they can be
     */
    public function checkMembers(array $ids, array $allowed, string $where, int|string $key) : void {
        foreach ($ids as $i => $id) {
            if (!in_array($id, $allowed, true) || array_search($id, $ids, true) !== $i) {
                throw $this->invalid(
                    sprintf('%s has to be a different entrant of %s.', Id::shown($id), $where),
                    "{$key}.{$i}",
                );
            }
        }
    }

    /**
     * A list in which every item is an id or the map of a rule.
     *
     * @template T of Rule
     *
     * @param class-string<T> $kind what the rules have to be
     *
     * @return list<int|string|T>
     */
    public function idsOrRules(int|string $key, string $kind) : array {
        $list = $this->list($key);

        return array_map(
            static fn (int|string $i) : int|string|Rule => is_array($list->data[$i]) ? $list->rule($i, $kind) : $list->id($i),
            array_keys($list->data),
        );
    }

    /**
     * A list of rules.
     *
     * @template T of Rule
     *
     * @param class-string<T> $kind what the rules have to be
     *
     * @return list<T>
     */
    public function rules(int|string $key, string $kind) : array {
        $list = $this->list($key);

        return array_map(static fn (int|string $i) : Rule => $list->rule($i, $kind), array_keys($list->data));
    }

    public function map(int|string $key) : self {
        $value = $this->value($key);
        if (!is_array($value) || !array_all($value, static fn (mixed $item, int|string $name) : bool => is_string($name))) {
            throw $this->wrong($key, 'a map', $value);
        }

        return new self($value, $this->rules, $this->pathTo($key), $this->groups, $this->find);
    }

    /**
     * @return list<self> a list of maps
     */
    public function maps(int|string $key) : array {
        $list = $this->list($key);

        return array_map($list->map(...), array_keys($list->data));
    }

    /**
     * The rule saved in the map at the key, made by the class that has its type name.
     *
     * @template T of Rule
     *
     * @param class-string<T> $kind what the rule has to be, for example a pairing
     *
     * @return T
     */
    public function rule(int|string $key, string $kind) : Rule {
        $state = $this->map($key);
        $type = $state->string('type');
        $class = $this->rules->class($type) ?? throw $state->invalid(
            sprintf('there is no rule of the type %s. An own rule class has to be passed when loading.', var_export($type, true)),
            'type',
        );
        if (!is_a($class, $kind, true)) {
            throw $state->invalid(sprintf("the rule %s can't be used here.", var_export($type, true)), 'type');
        }

        try {
            $rule = $class::fromState($state);
        } catch (InvalidStateException $e) {
            throw $e;
        } catch (Throwable $e) {
            // The class can be the application's own, and it can throw anything
            throw $state->invalid($e->getMessage(), previous: $e);
        }
        $state->refuseKeysBesides(['type' => $type] + $rule->toState());

        return $rule;
    }

    /**
     * Refuses every other key, so that a typo doesn't get lost.
     */
    public function only(string ...$keys) : void {
        $this->refuseKeysBesides(array_flip($keys));
    }

    /**
     * The exception that refuses this map or list, or the value at the key.
     */
    public function invalid(string $problem, int|string|null $key = null, ?Throwable $previous = null) : InvalidStateException {
        $path = null === $key ? $this->path : $this->pathTo($key);

        return new InvalidStateException("{$path}: {$problem}", previous: $previous);
    }

    /**
     * @param array<mixed> $known
     */
    private function refuseKeysBesides(array $known) : void {
        foreach ($this->data as $key => $value) {
            if (!array_key_exists($key, $known)) {
                throw $this->invalid('unknown key.', $key);
            }
            if (is_array($value) && is_array($known[$key])) {
                new self($value, $this->rules, $this->pathTo($key))->refuseKeysBesides($known[$key]);
            }
        }
    }

    private function list(int|string $key) : self {
        $value = $this->value($key);
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->wrong($key, 'a list', $value);
        }

        return new self($value, $this->rules, $this->pathTo($key), $this->groups, $this->find);
    }

    private function pathTo(int|string $key) : string {
        return ltrim("{$this->path}.{$key}", '.');
    }

    private function wrong(int|string $key, string $expected, mixed $value) : InvalidStateException {
        return $this->invalid(
            sprintf('has to be %s, not %s.', $expected, is_scalar($value) ? var_export($value, true) : get_debug_type($value)),
            $key,
        );
    }
}
