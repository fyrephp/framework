<?php
declare(strict_types=1);

namespace Tests\TestCase\View\Helpers\Form\Context\Shared;

trait CompositeRelationshipTestTrait
{
    public function testBelongsToCompositeForeignKey(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE contexts (
                id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL,
                parent_id INTEGER NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);

        $this->db->query(<<<'SQL'
            CREATE TABLE parents (
                tenant_id INTEGER NOT NULL,
                id INTEGER NOT NULL,
                PRIMARY KEY (tenant_id, id)
            )
        SQL);

        $this->model->belongsTo('Parents', [
            'foreignKey' => ['tenant_id', 'parent_id'],
        ]);

        $entity = $this->model->newEmptyEntity();

        $this->view->Form->open($entity);

        $this->assertSame(
            '<select id="tenant-id" name="tenant_id"></select>',
            $this->view->Form->input('tenant_id')
        );

        $this->assertSame(
            '<select id="parent-id" name="parent_id"></select>',
            $this->view->Form->input('parent_id')
        );
    }
}
