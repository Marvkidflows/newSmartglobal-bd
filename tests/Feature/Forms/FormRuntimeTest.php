<?php
// LOCATION: tests/Feature/Forms/FormRuntimeTest.php   (NEW)   WRITTEN, NOT EXECUTED (no PHP runtime in the build environment).
// The pure engine: conditional questions, per-type validation, answer clean-up. No database.

namespace Tests\Feature\Forms;

use App\Services\Forms\FormRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FormRuntimeTest extends TestCase
{
    private function f(string $key, string $type = 'text', array $extra = []): array
    {
        return $extra + ['key' => $key, 'label' => ucfirst($key), 'type' => $type, 'required' => false, 'options' => [], 'validation' => [], 'show_if' => null, 'sort_order' => 0];
    }

    public static function conditions(): array
    {
        return [
            'equals true'         => [['field' => 'a', 'op' => 'equals', 'value' => 'x'], ['a' => 'x'], true],
            'equals false'        => [['field' => 'a', 'op' => 'equals', 'value' => 'x'], ['a' => 'y'], false],
            'not_equals'          => [['field' => 'a', 'op' => 'not_equals', 'value' => 'x'], ['a' => 'y'], true],
            'in'                  => [['field' => 'a', 'op' => 'in', 'value' => ['x', 'z']], ['a' => 'z'], true],
            'in miss'             => [['field' => 'a', 'op' => 'in', 'value' => ['x', 'z']], ['a' => 'q'], false],
            'filled'              => [['field' => 'a', 'op' => 'filled'], ['a' => 'anything'], true],
            'filled but empty'    => [['field' => 'a', 'op' => 'filled'], ['a' => '  '], false],
            'empty'               => [['field' => 'a', 'op' => 'empty'], [], true],
            'multiselect equals'  => [['field' => 'a', 'op' => 'equals', 'value' => 'x'], ['a' => ['x', 'y']], true],
            'multiselect miss'    => [['field' => 'a', 'op' => 'equals', 'value' => 'q'], ['a' => ['x', 'y']], false],
            'checkbox true'       => [['field' => 'a', 'op' => 'equals', 'value' => true], ['a' => true], true],
            'no condition'        => [null, [], true],
        ];
    }

    #[DataProvider('conditions')]
    public function test_conditions(?array $cond, array $answers, bool $expected): void
    {
        $this->assertSame($expected, FormRuntime::conditionHolds($cond, $answers));
    }

    public function test_a_field_depending_on_a_hidden_field_sees_it_as_empty(): void
    {
        $fields = [
            $this->f('a', 'select', ['options' => ['x', 'y'], 'sort_order' => 0]),
            $this->f('b', 'text', ['show_if' => ['field' => 'a', 'op' => 'equals', 'value' => 'x'], 'sort_order' => 10]),
            $this->f('c', 'text', ['show_if' => ['field' => 'b', 'op' => 'filled'], 'sort_order' => 20]),
        ];

        $keys = fn (array $answers) => array_column(FormRuntime::visibleFields($fields, $answers), 'key');

        $this->assertSame(['a', 'b', 'c'], $keys(['a' => 'x', 'b' => 'hello']));
        $this->assertSame(['a', 'b'], $keys(['a' => 'x']));
        $this->assertSame(['a'], $keys(['a' => 'y', 'b' => 'smuggled', 'c' => 'smuggled']));
    }

    public function test_visible_fields_follow_sort_order(): void
    {
        $fields = [$this->f('b', 'text', ['sort_order' => 20]), $this->f('a', 'text', ['sort_order' => 10])];

        $this->assertSame(['a', 'b'], array_column(FormRuntime::visibleFields($fields, []), 'key'));
    }

    public function test_required_is_not_enforced_on_a_hidden_field_and_its_answer_is_discarded(): void
    {
        $fields = [
            $this->f('a', 'select', ['options' => ['x', 'y'], 'required' => true]),
            $this->f('b', 'text', ['required' => true, 'show_if' => ['field' => 'a', 'op' => 'equals', 'value' => 'x'], 'sort_order' => 10]),
        ];

        [$clean, $errors] = FormRuntime::validate($fields, ['a' => 'y', 'b' => 'should be dropped']);
        $this->assertSame([], $errors);
        $this->assertSame(['a' => 'y'], $clean);

        [, $errors] = FormRuntime::validate($fields, ['a' => 'x']);
        $this->assertArrayHasKey('answers.b', $errors);
    }

    public function test_text_limits_and_sanitising(): void
    {
        $fields = [$this->f('t', 'text', ['required' => true, 'validation' => ['min_length' => 3, 'max_length' => 20]])];

        $this->assertArrayHasKey('answers.t', FormRuntime::validate($fields, ['t' => 'ab'])[1]);
        $this->assertArrayHasKey('answers.t', FormRuntime::validate($fields, ['t' => str_repeat('a', 21)])[1]);
        $this->assertSame(['t' => 'Hello'], FormRuntime::validate($fields, ['t' => '<b>Hel</b>lo'])[0]);   // 12 raw characters, tags stripped after validation
    }

    public function test_email_phone_number_and_date_rules(): void
    {
        $fields = [
            $this->f('e', 'email'), $this->f('p', 'phone'),
            $this->f('n', 'number', ['validation' => ['min' => 1, 'max' => 10, 'integer' => true]]),
            $this->f('d', 'date', ['validation' => ['min_date' => '2026-01-01', 'max_date' => '2026-12-31']]),
        ];

        [$ok, $errors] = FormRuntime::validate($fields, ['e' => 'a@b.test', 'p' => '+234 801 234 5678', 'n' => '5', 'd' => '2026-06-15']);
        $this->assertSame([], $errors);
        $this->assertSame(5, $ok['n']);

        $bad = FormRuntime::validate($fields, ['e' => 'nope', 'p' => 'abc', 'n' => '11', 'd' => '2027-01-01'])[1];
        foreach (['answers.e', 'answers.p', 'answers.n', 'answers.d'] as $k) {
            $this->assertArrayHasKey($k, $bad, $k);
        }
        $this->assertArrayHasKey('answers.n', FormRuntime::validate($fields, ['n' => '2.5'])[1]);
    }

    public function test_select_radio_and_multiselect_only_accept_configured_options(): void
    {
        $fields = [
            $this->f('s', 'select', ['options' => ['A', 'B']]), $this->f('r', 'radio', ['options' => ['Yes', 'No']]),
            $this->f('m', 'multiselect', ['options' => ['X', 'Y', 'Z'], 'validation' => ['min_items' => 1, 'max_items' => 2]]),
        ];

        $this->assertSame([], FormRuntime::validate($fields, ['s' => 'A', 'r' => 'No', 'm' => ['X', 'Z']])[1]);

        $bad = FormRuntime::validate($fields, ['s' => 'C', 'r' => 'Maybe', 'm' => ['X', 'Y', 'Z']])[1];
        $this->assertArrayHasKey('answers.s', $bad);
        $this->assertArrayHasKey('answers.r', $bad);
        $this->assertArrayHasKey('answers.m', $bad);
        $this->assertArrayHasKey('answers.m.0', FormRuntime::validate($fields, ['m' => ['NOPE']])[1]);
    }

    public function test_required_checkbox_must_be_accepted_and_optional_checkbox_is_boolean(): void
    {
        $required = [$this->f('c', 'checkbox', ['required' => true])];
        $this->assertArrayHasKey('answers.c', FormRuntime::validate($required, ['c' => false])[1]);
        $this->assertArrayHasKey('answers.c', FormRuntime::validate($required, [])[1]);
        $this->assertSame(['c' => true], FormRuntime::validate($required, ['c' => '1'])[0]);

        $optional = [$this->f('c', 'checkbox')];
        $this->assertSame([], FormRuntime::validate($optional, [])[1]);
    }

    public function test_file_and_info_fields_never_take_part_in_answers(): void
    {
        $fields = [$this->f('f', 'file'), $this->f('i', 'info'), $this->f('t', 'text')];

        [$clean, $errors] = FormRuntime::validate($fields, ['f' => 'x', 'i' => 'y', 't' => 'ok']);
        $this->assertSame([], $errors);
        $this->assertSame(['t' => 'ok'], $clean);
    }

    public function test_empty_optional_answers_are_not_stored(): void
    {
        $fields = [$this->f('t', 'text'), $this->f('m', 'multiselect', ['options' => ['X']])];

        $this->assertSame([], FormRuntime::validate($fields, ['t' => '   ', 'm' => []])[0]);
    }

    public function test_text_strips_tags_and_control_characters(): void
    {
        $this->assertSame('alert(1)Hi', FormRuntime::text("<script>alert(1)</script>\x00Hi"));
        $this->assertSame("line1\nline2", FormRuntime::text("line1\nline2\x07", true));
        $this->assertSame('line1line2', FormRuntime::text("line1\nline2"));
    }
}
