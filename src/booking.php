<?php
declare(strict_types=1);
// Transactional booking primitives shared by the API and isolated integration tests.
function lockStart(): void {if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')db()->exec('BEGIN IMMEDIATE');else db()->beginTransaction();}

function commitTx(): void {if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')db()->exec('COMMIT');else db()->commit();}

function rollbackTx(): void {if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')db()->exec('ROLLBACK');elseif(db()->inTransaction())db()->rollBack();}

function lockSchedule(): void {
 if(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')one('SELECT name FROM settings WHERE name=? FOR UPDATE',['price']);
}

function ensureSlotFits(string $date,string $time,int $duration,int $excludeId=0,int $doctorId=0): void {
 $start=(int)substr($time,0,2)*60+(int)substr($time,3,2);$end=$start+$duration;
 if($end>1440)throw new DomainException('پایان جلسه نباید وارد روز بعد شود.');
 $neighbors=rows('SELECT visit_time,duration FROM slots WHERE visit_date=? AND enabled=1 AND id<>? AND doctor_id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$date,$excludeId,$doctorId?:((int)(one('SELECT id FROM practitioners ORDER BY id LIMIT 1')['id']??0))]);
 foreach($neighbors as $neighbor){$a=(int)substr($neighbor['visit_time'],0,2)*60+(int)substr($neighbor['visit_time'],3,2);$b=$a+(int)$neighbor['duration'];if($start<$b&&$end>$a)throw new DomainException('ساعت '.$time.' در تاریخ '.$date.' با جلسه دیگری هم‌پوشانی دارد.');}
}

function settle(string $token,string $ref): void {
 lockStart();try {$b=one('SELECT * FROM bookings WHERE token=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$token]);if(!$b)throw new RuntimeException('رزرو یافت نشد.');if($b['paid_at']!==null){commitTx();return;}
 // A verified payment after expiry is recorded for reconciliation, never overwrites another booking.
 $ok=query('UPDATE slots SET booked=1,hold_until=NULL WHERE id=? AND booked=0 AND hold_token=? AND hold_until>?',[$b['slot_id'],$token,time()])->rowCount();
 query('UPDATE bookings SET status=?,reference=?,paid_at=? WHERE token=?',[$ok?'paid':'review',$ref,time(),$token]);if($ok)linkConfirmedBooking((int)$b['id']);commitTx();}catch(Throwable $e){rollbackTx();throw $e;}
}
