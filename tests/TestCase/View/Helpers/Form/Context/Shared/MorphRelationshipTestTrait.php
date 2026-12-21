<?php
declare(strict_types=1);

namespace Tests\TestCase\View\Helpers\Form\Context\Shared;

use PHPUnit\Framework\Attributes\DataProvider;

trait MorphRelationshipTestTrait
{
    /**
     * @return array<string, array{bool}>
     */
    public static function morphParentProvider(): array
    {
        return [
            'edit the type column' => [true],
            'replace the parent entity' => [false],
        ];
    }

    public function testMorphNewParent(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE contexts (
                id INTEGER NOT NULL,
                subject_type VARCHAR(20),
                subject_id INTEGER,
                PRIMARY KEY (id)
            )
        SQL);

        $this->db->query(<<<'SQL'
            CREATE TABLE parents (
                id INTEGER NOT NULL,
                child_id INTEGER,
                PRIMARY KEY (id)
            )
        SQL);

        $this->model->morphTo('Subject', ['types' => ['parent' => 'Parents']]);

        $entity = $this->model->newEntity([
            'subject' => ['id' => 42],
        ], associated: ['Subject' => ['type' => 'parent']]);

        $this->view->Form->open($entity);

        $this->assertStringContainsString(
            'type="hidden"',
            $this->view->Form->input('subject.id')
        );
    }

    #[DataProvider('morphParentProvider')]
    public function testMorphReassignedParent(bool $editType): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE contexts (
                id INTEGER NOT NULL,
                subject_type VARCHAR(20),
                subject_id INTEGER,
                PRIMARY KEY (id)
            )
        SQL);

        $this->db->query(<<<'SQL'
            CREATE TABLE parents (
                id INTEGER NOT NULL,
                child_id INTEGER,
                PRIMARY KEY (id)
            )
        SQL);

        $this->db->query(<<<'SQL'
            CREATE TABLE children (
                id INTEGER NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);

        $subject = $this->model->morphTo('Subject', [
            'types' => [
                'parent' => 'Parents',
                'child' => 'Children',
            ],
        ]);

        $subject->getTargetFor('parent')->belongsTo('Children');

        $entity = $this->model->newEntity([
            'subject_type' => 'parent',
            'subject_id' => 42,
            'subject' => ['id' => 42],
        ], associated: ['Subject' => ['type' => 'parent']], clean: true);

        $this->view->Form->open($entity);

        $this->assertStringStartsWith(
            '<select ',
            $this->view->Form->input('subject.child_id')
        );

        if ($editType) {
            $entity->set('subject_type', 'child');
        } else {
            $child = $subject->getTargetFor('child')->newEmptyEntity();
            $entity->set('subject', $child);
        }

        $this->assertStringContainsString(
            'type="text"',
            $this->view->Form->input('subject.child_id')
        );
    }
}
