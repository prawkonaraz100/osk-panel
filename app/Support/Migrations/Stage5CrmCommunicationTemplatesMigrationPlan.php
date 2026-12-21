<?php

namespace App\Support\Migrations;

use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class Stage5CrmCommunicationTemplatesMigrationPlan
{
    public const PLAN_IDENTITY = '43a56b264e341d5b6e4f4c7f274dc47444369273';
    public const EXECUTION_IDENTITY = 'crm-communication-templates-v1-2026-12-21';
    private const PLAN_FILE = 'database/migration-plan/stage5-crm-communication-templates-plan.json';
    private const REGISTRY_FILE = 'database/migration-plan/stage5-crm-communication-templates-implementations.json';
    private const AUTHORITY_FILE = 'specs/database/crm-communication-templates.yml';
    private const ROOT = 'database/migrations/stage5/crm-communication-templates';
    private const NODE = 'S5CRM-TBL-COMMUNICATION-TEMPLATES';
    private const PHASES = ['preflight','expand','validate'];

    public function validate(): void
    {
        $registry=json_decode((string)file_get_contents(base_path(self::REGISTRY_FILE)),true,512,JSON_THROW_ON_ERROR);
        $plan=json_decode((string)file_get_contents(base_path(self::PLAN_FILE)),true,512,JSON_THROW_ON_ERROR);
        $this->assert($this->blob(self::PLAN_FILE)===self::PLAN_IDENTITY,'CRM communication templates plan identity mismatch.');
        $this->assert(($registry['plan_git_blob']??null)===self::PLAN_IDENTITY,'CRM communication templates registry plan mismatch.');
        $this->assert(($registry['helper_git_blob']??null)===$this->blob('app/Support/Migrations/CrmCommunicationTemplatesSchema.php'),'CRM communication templates helper blob mismatch.');
        $this->assert($this->blob(self::AUTHORITY_FILE)===$plan['source']['authority_git_blob'],'CRM communication templates authority mismatch.');
        $steps=$registry['implemented_steps']??[];
        $this->assert(array_column($steps,'phase')===self::PHASES,'CRM communication templates phase registry mismatch.');
        $actual=[];
        foreach($steps as $step){
            $this->assert($step['node_id']===self::NODE&&$step['restart_classification']==='manual_review'&&$step['safe_down']===false,'Unsafe CRM communication templates migration registration.');
            $this->assert($this->blob($step['migration_file'])===$step['file_git_blob'],'CRM communication templates migration blob mismatch.');
            $actual[]=$step['migration_file'];
        }
        $files=[];$iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path(self::ROOT)));
        foreach($iterator as $item)if($item->isFile()&&$item->getExtension()==='php')$files[]=str_replace('\\','/',substr($item->getPathname(),strlen(base_path())+1));
        sort($files);sort($actual);$this->assert($files===$actual,'Unregistered CRM communication templates migration file.');
        $this->assert(($plan['phase_order']??null)===self::PHASES&&($plan['nodes'][0]['node_id']??null)===self::NODE,'CRM communication templates authority plan invalid.');
        $this->assert((glob(base_path('database/migrations/*_*.php'))?:[])===[],'Default Laravel migration discovery must remain empty.');
    }
    public function identity():string{return self::PLAN_IDENTITY;}
    public function executionIdentity():string{return self::EXECUTION_IDENTITY;}
    public function phaseSteps(string $phase):array{
        if(!in_array($phase,self::PHASES,true))throw new LogicException('Unknown CRM communication templates phase.');
        $registry=json_decode((string)file_get_contents(base_path(self::REGISTRY_FILE)),true,512,JSON_THROW_ON_ERROR);
        return array_values(array_filter($registry['implemented_steps'],static fn(array $step):bool=>$step['phase']===$phase));
    }
    public function assertPhaseEntry(string $phase,array $applied):void{
        $index=array_search($phase,self::PHASES,true);if($index===false)throw new LogicException('Unknown CRM communication templates phase.');
        if(!in_array('2026_12_13_000030_validate_sales_crm_contacts',$applied,true))throw new LogicException('Sales CRM contacts must be validated before communication templates.');
        foreach(array_slice(self::PHASES,0,$index) as $prior)foreach($this->phaseSteps($prior) as $step)if(!in_array($step['migration_name'],$applied,true))throw new LogicException('Earlier CRM communication templates phase is incomplete.');
    }
    private function blob(string $path):string{$bytes=(string)file_get_contents(base_path($path));return sha1('blob '.strlen($bytes)."\0".$bytes);}
    private function assert(bool $condition,string $message):void{if(!$condition)throw new LogicException($message);}
}
