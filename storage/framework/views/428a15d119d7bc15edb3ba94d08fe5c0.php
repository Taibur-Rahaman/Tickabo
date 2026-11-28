
<nav class="panel-nav" data-panel-nav="<?php echo e($nav['area']); ?>" aria-label="<?php echo e($nav['label']); ?> navigation">
    <span class="panel-nav__badge"><?php echo e($nav['label']); ?></span>
    <ul class="panel-nav__links">
        <?php $__currentLoopData = $nav['links']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $link): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <li><a class="panel-nav__link" href="<?php echo e($link['path']); ?>"<?php if($link['current']): ?> aria-current="page"<?php endif; ?>><?php echo e($link['label']); ?></a></li>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
    </ul>
    <button class="panel-nav__signout" type="button" data-nav-signout>Sign out</button>
</nav>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/nav/bar.blade.php ENDPATH**/ ?>