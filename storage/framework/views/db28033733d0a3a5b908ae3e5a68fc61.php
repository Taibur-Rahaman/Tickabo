<?php $__env->startSection('content'); ?>

<section class="hero" aria-labelledby="hero-title">
    <p class="pill pill--hero rise" style="--i: 0">
        <?php if($on_sale_now): ?>
            <span class="dot" aria-hidden="true"></span>এখন টিকিট বিক্রি চলছে
        <?php else: ?>
            বাংলাদেশের ইভেন্ট, তারিখ ধরে
        <?php endif; ?>
    </p>
    <h1 id="hero-title" class="rise" style="--i: 1">ইভেন্ট খুঁজুন।<br>টিকিট কাটুন।</h1>
    <p class="hero-sub rise" style="--i: 2">কোথায়, কখন, দাম কত থেকে শুরু, টিকিট আছে কি না: এক নজরে। পছন্দেরটা নিজের ক্যালেন্ডারে রেখে দিন।</p>
    <form class="hero-search rise" style="--i: 3" action="/" method="get" role="search">
        <?php if(! empty($demo)): ?><input type="hidden" name="preview" value="demo"><?php endif; ?>
        <label class="visually-hidden" for="hero-q">ইভেন্ট বা ভেন্যুর নাম</label>
        <input id="hero-q" name="q" type="search" value="<?php echo e($q); ?>" placeholder="ইভেন্ট বা ভেন্যুর নাম লিখুন" autocomplete="off">
        <button class="btn btn--black" type="submit">টিকিট খুঁজুন</button>
    </form>
</section>


<?php if($q === '' && $live_total > 0): ?>
    <section class="proof" aria-label="ইভেন্টের সংখ্যা">
        <p>
            <?php if(! empty($demo)): ?>
                নমুনায় <strong><?php echo e(\App\Modules\Marketplace\Support\Bangla::count($live_total)); ?></strong> ইভেন্ট
            <?php else: ?>
                এখন Tickabo-তে <strong><?php echo e(\App\Modules\Marketplace\Support\Bangla::count($live_total)); ?></strong> আসন্ন ইভেন্টের টিকিট
            <?php endif; ?>
        </p>
    </section>
<?php endif; ?>

<main id="events" class="section events" tabindex="-1">
    <div class="wrap">
        <header class="sec-head">
            <?php if($q !== ''): ?>
                <h2>"<?php echo e($q); ?>" খুঁজে <?php echo e(\App\Modules\Marketplace\Support\Bangla::count($tickets_total)); ?> ইভেন্ট</h2>
                <p><a href="<?php echo e($homeUrl); ?>#events">সব ইভেন্ট দেখুন</a></p>
            <?php else: ?>
                <h2>সব ইভেন্ট</h2>
                <?php if($tickets_total > 0): ?>
                    <p>সবচেয়ে কাছের তারিখ আগে।</p>
                <?php endif; ?>
            <?php endif; ?>
        </header>

        <?php if($tickets_total > 0): ?>
            <div class="grid">
                <?php $__currentLoopData = $tickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ti => $t): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <?php echo $__env->make('marketplace.partials.card', ['t' => $t, 'lead' => $ti === 0], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </div>
        <?php elseif($q !== ''): ?>
            <div class="empty">
                <h3>এই নামে কোনো আসন্ন ইভেন্ট পাওয়া যায়নি</h3>
                <p>অন্য শব্দে খুঁজুন, অথবা <a href="<?php echo e($homeUrl); ?>#events">সব ইভেন্ট দেখুন</a>।</p>
            </div>
        <?php else: ?>
            <div class="empty">
                <h3>এখনো কোনো ইভেন্ট প্রকাশিত হয়নি</h3>
                <p>আয়োজকেরা নতুন ইভেন্ট প্রকাশ করলেই এখানে আর ক্যালেন্ডারে দেখা যাবে, সঙ্গে দাম আর টিকিট আছে কি না।</p>
            </div>
        <?php endif; ?>

        <?php if($has_more): ?>
            <p class="more">আরও ইভেন্ট আছে। <a href="<?php echo e(route('events.page')); ?>">পুরো তালিকা দেখুন</a></p>
        <?php endif; ?>
    </div>
</main>

<?php if($calendar): ?>
<section class="section cal" id="calendar" aria-labelledby="cal-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="cal-title">ক্যালেন্ডার</h2>
            <p>একটা তারিখে চাপ দিন: সেদিন কোথায় কী আছে, আর পরের তারিখগুলোতে কটা ইভেন্ট।</p>
        </header>
        <div class="cal-body">
            <div class="cal-months">
                <?php $__currentLoopData = $calendar['months']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $mi => $month): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <div class="cal-month" data-month="<?php echo e($month['key']); ?>" <?php if($month['key'] !== $calendar['selected_month']): ?> hidden <?php endif; ?>>
                        <div class="cal-nav">
                            <button class="cal-step" type="button" data-step="-1" aria-label="আগের মাস" <?php if($mi === 0): ?> disabled <?php endif; ?>>‹</button>
                            <h3><?php echo e($month['label']); ?></h3>
                            <button class="cal-step" type="button" data-step="1" aria-label="পরের মাস" <?php if($mi === count($calendar['months']) - 1): ?> disabled <?php endif; ?>>›</button>
                        </div>
                        <div class="cal-grid">
                            <?php $__currentLoopData = $calendar['week_head']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $wd): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <span class="cal-wd" aria-hidden="true"><?php echo e($wd); ?></span>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                            <?php $__currentLoopData = $month['cells']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $cell): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <?php if($cell === null): ?>
                                    <span class="cal-cell cal-cell--blank" aria-hidden="true"></span>
                                <?php elseif($cell['count'] > 0): ?>
                                    <button class="cal-cell cal-cell--has<?php echo e($cell['is_today'] ? ' is-today' : ''); ?><?php echo e($cell['key'] === $calendar['selected'] ? ' is-on' : ''); ?>"
                                            type="button" data-day="<?php echo e($cell['key']); ?>" aria-label="<?php echo e($cell['label']); ?>"
                                            aria-pressed="<?php echo e($cell['key'] === $calendar['selected'] ? 'true' : 'false'); ?>">
                                        <span class="cal-n"><?php echo e($cell['day']); ?></span>
                                        <span class="cal-c"><?php echo e($cell['count_label']); ?></span>
                                    </button>
                                <?php else: ?>
                                    <span class="cal-cell<?php echo e($cell['is_today'] ? ' is-today' : ''); ?><?php echo e($cell['is_past'] ? ' is-past' : ''); ?>" aria-label="<?php echo e($cell['label']); ?>">
                                        <span class="cal-n"><?php echo e($cell['day']); ?></span>
                                    </span>
                                <?php endif; ?>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </div>
                    </div>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </div>

            <div class="cal-panels" aria-live="polite">
                <?php $__currentLoopData = $calendar['panels']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $panel): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <section class="cal-panel" data-panel="<?php echo e($panel['key']); ?>" aria-label="<?php echo e($panel['label']); ?>" <?php if($panel['key'] !== $calendar['selected']): ?> hidden <?php endif; ?>>
                        <h3><?php echo e($panel['label']); ?></h3>
                        <p class="cal-panel-count"><?php echo e($panel['count_label']); ?></p>
                        <ul class="cal-events">
                            <?php $__currentLoopData = $panel['events']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $t): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <li>
                                    <a href="#<?php echo e($t['id']); ?>"><?php echo e($t['title']); ?></a>
                                    <span><?php echo e($t['time_text']); ?>, <?php echo e($t['venue']); ?></span>
                                    <span class="pill pill--<?php echo e($t['state_class']); ?>"><?php echo e($t['state_label']); ?></span>
                                </li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                        <?php if(count($panel['next']) > 0): ?>
                            <h4>পরের তারিখগুলো</h4>
                            <ul class="cal-next">
                                <?php $__currentLoopData = $panel['next']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $n): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                    <li><button type="button" data-day="<?php echo e($n['key']); ?>"><?php echo e($n['label']); ?> <span><?php echo e($n['count_label']); ?></span></button></li>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section org" id="organizer" aria-labelledby="org-title">
    <div class="wrap org-grid">
        <div class="org-copy">
            <h2 id="org-title">ইভেন্ট আয়োজক হোন</h2>
            <p class="org-lede">টিকিট বিক্রি থেকে গেটে ঢোকা পর্যন্ত, সব এক জায়গায়।</p>
            
            <p class="org-lede"><a href="/organizers">আয়োজকদের পাতায় বিস্তারিত দেখুন আর সাইন আপ করুন</a></p>
            <ul class="org-why">
                <li>ক্রেতা তারিখ ধরে ইভেন্ট খোঁজেন, আর এক চাপে নিজের Google বা Apple ক্যালেন্ডারে রাখেন, সঙ্গে টিকিট কেনার লিংক।</li>
                <li>টিকিট আছে কি না, সব সময় আসল হিসাব দেখায়। বিক্রি শেষ হলে সঙ্গে সঙ্গে "সব টিকিট শেষ"।</li>
            </ul>
            <dl class="org-list">
                <div><dt>ইন্টারনেট ছাড়াও গেট চলে</dt><dd>নেট না থাকলেও স্টাফের ফোনে টিকিট স্ক্যান হয়; নেট ফিরলে সব মিলিয়ে নেয়।</dd></div>
                <div><dt>এক কোডে গেট স্টাফ</dt><dd>গেট কোড দিলেই স্টাফের ফোন সেই গেটের জন্য তৈরি। আলাদা সেটআপ লাগে না।</dd></div>
                <div><dt>এক টিকিটে একবার প্রবেশ</dt><dd>প্রতিটি QR একবারই ঢোকায়। দ্বিতীয় স্ক্যান আটকায়, তালিকায় থেকে যায়।</dd></div>
                <div><dt>টিকিট সরাসরি ক্রেতার কাছে</dt><dd>কেনার পর ইমেইলে আর অ্যাকাউন্টের পাতায় QR টিকিট।</dd></div>
                <div><dt>বিনা মূল্যের টিকিটও</dt><dd>ফ্রি টিকিট একই নিয়মে স্ক্যান আর হিসাব হয়।</dd></div>
                <div><dt>কে কী করল, সব লেখা থাকে</dt><dd>অনুমোদন, বদল, রিফান্ড: পুরো ইতিহাস আপনার পাতায়।</dd></div>
            </dl>
        </div>

        
        <form class="org-signup" aria-labelledby="signup-title">
            <h3 id="signup-title">আয়োজক সাইন আপ</h3>
            <p>সাইন আপের পর অ্যাকাউন্ট অনুমোদন হলে ইভেন্ট খোলা, টিকিটের ধরন, গেট কোডসহ সব কাজের পাতা খুলবে।</p>
            <label>ইমেইল<input name="email" type="email" autocomplete="email" disabled></label>
            <button class="btn btn--black" type="submit" disabled aria-describedby="signup-note">সাইন আপ করুন</button>
            <p class="org-note" id="signup-note">শীঘ্রই চালু হবে।</p>
        </form>
    </div>
</section>

<section class="section faq" id="faq" aria-labelledby="faq-title">
    <div class="wrap faq-in">
        <h2 id="faq-title">প্রশ্ন আর উত্তর</h2>
        <div class="faq-list">
            <details>
                <summary>টিকিট কেনার পর কোথায় পাব?</summary>
                <p>ইমেইলে, আর আপনার অ্যাকাউন্টের পাতায়। প্রতিটি টিকিটে আলাদা QR থাকে।</p>
            </details>
            <details>
                <summary>এক টিকিটে কতবার ঢোকা যায়?</summary>
                <p>একবার। গেটে প্রথম স্ক্যানেই টিকিট ব্যবহৃত হয়ে যায়; একই টিকিট আবার স্ক্যান করলে আটকে যায়।</p>
            </details>
            <details>
                <summary>"ক্যালেন্ডারে রাখুন" চাপলে কী হয়?</summary>
                <p>ইভেন্টটা আপনার Google বা Apple ক্যালেন্ডারে যোগ হয়, সঙ্গে টিকিট কেনার লিংক। পরে সেই লিংক থেকেই ফিরে এসে কিনতে পারবেন।</p>
            </details>
            <details>
                <summary>টাকা ফেরত পাওয়া যায়?</summary>
                <p>নিজে থেকে রিফান্ড চাওয়ার ব্যবস্থা এখনো নেই। ইভেন্টের আয়োজক বা Tickabo-র অ্যাডমিন রিফান্ড করতে পারেন; তখন টিকিটটি আর গেটে চলে না।</p>
            </details>
            <details>
                <summary>আমি ইভেন্ট আয়োজন করতে চাই। কীভাবে শুরু করব?</summary>
                <p>আয়োজক সাইন আপ শীঘ্রই চালু হবে। সাইন আপ আর অনুমোদনের পর ইভেন্ট, টিকিট আর গেট কোডের কাজের পাতা খুলবে।</p>
            </details>
        </div>
    </div>
</section>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('marketplace.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/p2-eventlist-r18-verify/resources/views/marketplace/home.blade.php ENDPATH**/ ?>