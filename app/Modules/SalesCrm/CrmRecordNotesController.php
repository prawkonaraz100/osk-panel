<?php

namespace App\Modules\SalesCrm;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class CrmRecordNotesController
{
    public function __construct(private readonly CrmRecordNotesService $records) {}

    public function notes(Request $request,string $entityType,string $recordId):JsonResponse
    {
        return response()->json($this->records->notes($this->sessionId($request),$entityType,$recordId))->header('Cache-Control','private, no-store');
    }
    public function addNote(Request $request,string $entityType,string $recordId):JsonResponse
    {
        $input=Validator::make($request->all(),['body'=>['required','string','min:1','max:5000']])->validate();
        return response()->json($this->records->addNote($this->sessionId($request),$entityType,$recordId,$input['body'],$this->requestId($request)),201)->header('Cache-Control','private, no-store');
    }
    public function redactNote(Request $request,string $entityType,string $recordId,string $noteId):JsonResponse
    {
        $input=Validator::make($request->all(),['reason'=>['required','string','min:3','max:200']])->validate();
        return response()->json($this->records->redactNote($this->sessionId($request),$entityType,$recordId,$noteId,$input['reason'],$this->requestId($request)))->header('Cache-Control','private, no-store');
    }
    public function attachments(Request $request,string $entityType,string $recordId):JsonResponse
    {
        return response()->json($this->records->attachments($this->sessionId($request),$entityType,$recordId))->header('Cache-Control','private, no-store');
    }
    public function download(Request $request,string $entityType,string $recordId,string $attachmentId):StreamedResponse
    {
        $file=$this->records->download($this->sessionId($request),$entityType,$recordId,$attachmentId);
        return response()->streamDownload(static function()use($file):void{echo $file['bytes'];},
            $file['filename'],['Content-Type'=>$file['mime'],'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function deleteAttachment(Request $request,string $entityType,string $recordId,string $attachmentId):JsonResponse
    {
        return response()->json($this->records->deleteAttachment($this->sessionId($request),$entityType,$recordId,$attachmentId,$this->requestId($request)))->header('Cache-Control','private, no-store');
    }
    private function sessionId(Request $request):string
    {
        $id=$request->session()->get('auth_session_id');
        if(!is_string($id)||$id==='')throw new AuthenticationException('Authenticated application session required.');
        return $id;
    }
    private function requestId(Request $request):string{return (string)$request->attributes->get('request_id');}
}
