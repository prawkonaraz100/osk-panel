<?php

namespace Database\Seeders;

use App\Modules\FormalDocuments\FormalTrainingDocumentRenderer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class FormalTrainingDocumentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $templates = [
                ['0199f88d-8d00-7000-8000-000000000102', 'theory_delivery_journal', 'v1', FormalTrainingDocumentRenderer::RENDERER_VERSION],
            ];
            // Compatibility stage: initialize only V1 in an empty card catalog.
            // Existing bindings, including an already used V2, remain untouched.
            if (! DB::table('formal_training_document_templates')->where('document_type', 'training_record_card')->exists()) {
                $templates[] = ['0199f88d-8d00-7000-8000-000000000101', 'training_record_card', 'v1', FormalTrainingDocumentRenderer::RENDERER_VERSION];
            }

            foreach ($templates as [$templateId, $documentType, $templateVersion, $rendererVersion]) {
                DB::table('formal_training_document_templates')->insertOrIgnore([
                    'id' => $templateId,
                    'document_type' => $documentType,
                    'template_version' => $templateVersion,
                    'renderer_version' => $rendererVersion,
                    'template_content_hash' => hash(
                        'sha256',
                        'prawkonaraz|formal_training_document|'.$documentType.'|'.$templateVersion.'|'.$rendererVersion,
                    ),
                    'effective_from' => '2026-01-01 00:00:00+00',
                    'effective_to' => null,
                    'created_at' => now(),
                ]);
            }
        });
    }
}
