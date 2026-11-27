<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * เพิ่มคอลัมน์ department_other_text สำหรับตราประทับกลุ่มงาน ข้อ 6 "อื่น ๆ ......."
 * (โดยกำหนดให้กลุ่มบริหารทั่วไปเป็นผู้ดูแลเอกสาร)
 */
class m261127_000021_add_department_other_text_to_document extends Migration
{
    public function safeUp(): void
    {
        $table = $this->db->schema->getTableSchema('{{%document}}', true);
        if ($table !== null && !isset($table->columns['department_other_text'])) {
            $this->addColumn(
                '{{%document}}',
                'department_other_text',
                $this->string(120)->null()->after('department_id')
            );
        }
    }

    public function safeDown(): void
    {
        $table = $this->db->schema->getTableSchema('{{%document}}', true);
        if ($table !== null && isset($table->columns['department_other_text'])) {
            $this->dropColumn('{{%document}}', 'department_other_text');
        }
    }
}
