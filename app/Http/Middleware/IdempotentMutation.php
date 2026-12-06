<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class IdempotentMutation
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethod('GET')) return $next($request);
        $key = $request->header('Idempotency-Key');
        if (!$key) return $next($request);
        abort_unless(is_string($key) && preg_match('/^[A-Za-z0-9_-]{16,80}$/D',$key),422,'Invalid idempotency key.');
        $input=$request->except(array_keys($request->allFiles())); ksort($input);
        $files=[];
        foreach ($request->allFiles() as $name=>$file) $files[$name]=hash_file('sha256',$file->getRealPath());
        $fingerprint=hash('sha256',json_encode([$request->path(),$input,$files],JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($key,$fingerprint,$request,$next) {
            DB::table('idempotency_requests')->insertOrIgnore(['user_id'=>$request->user()->id,'key'=>$key,'fingerprint'=>$fingerprint]);
            $row=DB::table('idempotency_requests')->where('user_id',$request->user()->id)->where('key',$key)->lockForUpdate()->first();
            abort_unless(hash_equals($row->fingerprint,$fingerprint),409,'This request key was already used for different input.');
            if ($row->response !== null) return response($row->response,$row->status)->header('Content-Type','application/json');
            $response=$next($request);
            if ($response->getStatusCode()<400) DB::table('idempotency_requests')->where('id',$row->id)->update(['response'=>$response->getContent(),'status'=>$response->getStatusCode()]);
            if ($response->getStatusCode()>=400) DB::table('idempotency_requests')->where('id',$row->id)->delete();
            return $response;
        });
    }
}
