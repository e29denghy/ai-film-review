<?php
use App\Models\User;
use Illuminate\Support\Facades\{Artisan,DB,Validator};

Artisan::command('review:owner', function(){
 if(User::exists()){ $this->error('已有本地所有者。');return 1; }
 $email=trim((string)$this->ask('登录邮箱'));
 $password=$this->secret('口令（至少 12 位）');
 if(Validator::make(compact('email','password'),['email'=>'required|email|max:254','password'=>'required|string|min:12|max:72'])->fails() ||
 strlen($password)>72 || $this->secret('再次输入口令')!==$password){
   $this->error('请核对邮箱与两次口令（上限 72 字节）。');return 1;
 }
 DB::transaction(function()use($email,$password){
  if(User::exists()) throw new RuntimeException('已有本地所有者。');
  User::create(['name'=>'创作者','email'=>$email,'password'=>$password]);
 });
 $this->info('已创建本地所有者。');
})->purpose('交互式创建唯一的本地所有者');
