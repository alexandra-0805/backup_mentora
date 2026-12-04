<?php
$pathway='employee';$pageTitle='Employee pathway';$activePage='overview.php';require __DIR__.'/../../includes/applicant_layout.php';
require_once __DIR__.'/../../includes/hiring_progress.php';
$progress=mentora_hiring_progress($pdo,$currentUser,'employee');
$stepState=array_column($progress['steps'],'state','label');
// Steps not reached yet are grey (applicant.css .is-locked), like the locked pages in the sidebar.
$badge=static fn(
    string $state,
    string $done,
    string $current,
    string $upcoming
): string => match($state){'done'=>'<span class="badge">'.$done.'</span>','current'=>'<span class="badge info">'.$current.'</span>',default=>'<span class="badge locked">'.$upcoming.'</span>'};
$row=static fn(string $state): string => $state==='upcoming'?' class="is-locked" title="Opens when you reach this step"':'';
$stepDetail=array_column($progress['steps'],'detail','label');
?>
<div class="admin-heading">
    <div>
        <h1>Employee pathway</h1>
        <p>Track your hiring progress, upcoming milestones, and next steps in one place.</p>
    </div>
</div>
<div class="applicant-banner">
    <strong>Welcome to your Mentora workspace.</strong>Your application, evaluation, training, and department details are kept together here.</div>
<?php mentora_render_hiring_progress($progress,'Hiring progress'); ?>
<div class="admin-grid"><section class="pathway-card"><h3>Pathway summary</h3><ul class="status-list">
<li<?= $row($stepState['Application']) ?>><span>1. Application verified</span><?= $badge($stepState['Application'],'Complete','Form needed','Form needed') ?></li>
<li<?= $row($stepState['Screening']) ?>><span>2. AI screening &amp; HR decision</span><?= $badge($stepState['Screening'],'Accepted',htmlspecialchars($stepDetail['Screening']),'Upcoming') ?></li>
<li<?= $row($stepState['Evaluation']) ?>><span>3. Evaluation review</span><?= $badge($stepState['Evaluation'],'Complete','In review','Upcoming') ?></li>
<li<?= $row($stepState['Interview & offer']) ?>><span>4. Interview &amp; offer</span><?= $badge($stepState['Interview & offer'],'Complete','In progress','Upcoming') ?></li>
<li<?= $row($stepState['Training']) ?>><span>5. Training</span><?= $badge($stepState['Training'],'Complete',htmlspecialchars($stepDetail['Training']),'Upcoming') ?></li>
<li<?= $row($stepState['Department']) ?>><span>6. Department</span><?= $badge($stepState['Department'],htmlspecialchars($stepDetail['Department']),'Awaiting assignment','Upcoming') ?></li>
</ul></section><section class="pathway-card"><h3>Next steps</h3><ul class="checklist">
<?php
$next=[
  'Application'=>['Complete your application form or upload your resume','form.php'],
  'Screening'=>['Wait for the HR decision on your screened application','overview.php'],
  'Evaluation'=>['Wait for your evaluation results','evaluation.php'],
  'Interview & offer'=>['Prepare for your interview with HR','evaluation.php'],
  'Training'=>['Complete your employee training','training.php'],
  'Department'=>['Review your assigned department','department.php'],
];
foreach($progress['steps'] as $step):
  if($step['state']==='done')continue;
  [$text,$href]=$next[$step['label']]; ?>
<?php if($step['state']==='current'): ?>
<li class="pending is-current"><a href="<?= $href ?>"><?= htmlspecialchars($text) ?></a></li>
<?php else: ?>
<li class="pending is-locked" title="Opens when you reach this step"><?= htmlspecialchars($text) ?></li>
<?php endif; ?>
<?php endforeach; ?>
<?php if(mentora_page_locked($progress,'employee','reporting.php')===null): ?>
<li class="pending is-current"><a href="reporting.php">Submit your end-of-day report for today</a></li>
<?php else: ?>
<li class="pending is-locked" title="Opens when you reach Training">End-of-day reports open when you reach Training</li>
<?php endif; ?>
</ul></section></div>
<?php mentora_render_connection_card($pdo,(int)$currentUser['id'],'employee',$lockedPages??[]); ?>
<?php require __DIR__.'/../../includes/applicant_footer.php'; ?>
