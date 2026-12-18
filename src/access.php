<?php
declare(strict_types=1);
function role(): string {return $_SESSION['user']['role']??'guest';}
function rolePermissions(string $role): array {
 return match($role){
 'admin'=>['practitioners','dashboard','bookings','slots','finance','articles','categories','slides','layout','media','users','messages','settings','backups','audit','patients','access','billing','reports','sms'],
 'doctor'=>['patients','agenda','clinical','reports','billing'],
 'secretary'=>['patients','bookings','slots','messages'],
 'accountant'=>['finance','billing','reports'],
 'writer'=>['articles','categories','media'],
 default=>[]};
}
function requirePermission(string $permission): void {if(!in_array($permission,rolePermissions(role()),true)) {accessEvent(null,'access.denied',$permission);fail('اجازه دسترسی به این بخش را ندارید.',403);}}
function accessEvent(?int $patient,string $action,string $entity=''): void {query('INSERT INTO access_events(actor_id,patient_id,action,entity,created_at) VALUES(?,?,?,?,?)',[$_SESSION['user']['id']??null,$patient,$action,$entity,time()]);}
function currentId(): int {return (int)($_SESSION['user']['id']??0);}
function patientRecord(int $id,string $scope): array {
 $p=one('SELECT * FROM patients WHERE id=?',[$id]);if(!$p)fail('پرونده یافت نشد.',404);
 $own=currentId()>0&&(int)$p['user_id']===currentId();
 $assigned=role()==='doctor'&&(int)$p['doctor_id']===currentId();
 $care=role()==='doctor'&&hasConfirmedCare($id,currentId());
 $grant=one('SELECT id FROM patient_access WHERE patient_id=? AND user_id=? AND scope=? AND (expires_at IS NULL OR expires_at>?)',[$id,currentId(),$scope,time()]);
 $allowed=match($scope){
 'portal'=>$own,
 'demographics'=>in_array(role(),['admin','secretary'],true)||$assigned||$care||(role()==='doctor'&&one("SELECT id FROM patient_access WHERE patient_id=? AND user_id=? AND scope='clinical.read' AND (expires_at IS NULL OR expires_at>?)",[$id,currentId(),time()])),
 'clinical.read'=>$assigned||$care||($grant&&role()==='doctor'),
 'clinical.write'=>$assigned||$care||($grant&&role()==='doctor'),
 'billing'=>in_array(role(),['admin','accountant'],true)||$assigned||($grant&&role()==='doctor'),
 default=>false};
 if(!$allowed){accessEvent($id,'patient.denied',$scope);fail('دسترسی به این بخش پرونده مجاز نیست.',403);}return $p;
}
function establishLogin(array $user): void {
 session_regenerate_id(true);$_SESSION['user']=array_intersect_key($user,array_flip(['id','name','email','role']));$_SESSION['auth_stamp']=hash('sha256',$user['password']);$_SESSION['authenticated_at']=time();$_SESSION['auth_epoch']=setting('_auth_epoch');
}
function authorizeLegacy(string $action,array $p): void {
 if(!str_starts_with($action,'admin_'))return;
 $permission=match($action){
 'admin_data'=>(string)($_GET['type']??'dashboard'),
 'admin_save','admin_delete'=>(string)($p['type']??''),
 'admin_slots','admin_slot_save'=>'slots','admin_cancel'=>'bookings',
 'admin_export'=>'finance','admin_upload'=>'media','admin_user'=>'users',
 'admin_backup','admin_download','admin_restore'=>'backups','admin_gateway'=>'settings',default=>'NEVER'};
 requirePermission($permission);
}
